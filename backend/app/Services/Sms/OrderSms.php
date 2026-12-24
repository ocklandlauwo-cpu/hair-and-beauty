<?php

namespace App\Services\Sms;

use App\Models\Business;
use App\Models\CustomerOrder;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Sms\SmsPhone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Stationery customer-order SMS (Phase 3, P3-1), through SmsSender (allowance, packs, Beem).
 *
 * - Order ready: once, when the order is completed (setting order_ready_sms, on by default). A
 *   failure never undoes the completion: the order keeps ready_sms_at, or ready_sms_error.
 * - Debt reminders, automatic (setting debt_reminder_sms, on by default): from the collection
 *   deadline (or 3 days after completion), then every 7 days while owing, at most 3 per order;
 *   one a day at most. Their period_key is "auto:<order>:<date>".
 * - Debt reminders by the owner: any time, but not twice a day for one order ("manual:<order>:<date>").
 */
final class OrderSms
{
    public const READY_SETTING = 'order_ready_sms';

    public const DEBT_SETTING = 'debt_reminder_sms';

    public const AUTO_MAX = 3;

    public const AUTO_EVERY_DAYS = 7;

    /** Days after completion for the first reminder of an order with no deadline. */
    public const NO_DEADLINE_DAYS = 3;

    public function __construct(private readonly SmsSender $sender) {}

    public static function enabled(Business $b, string $setting): bool
    {
        return (bool) ($b->settings[$setting] ?? true);
    }

    /** Sends the "ready for collection" SMS once; records the outcome on the order. Never throws. */
    public function sendReady(CustomerOrder $order, ?User $by = null): void
    {
        $business = Business::findOrFail($order->business_id);
        if (! self::enabled($business, self::READY_SETTING) || $order->ready_sms_at !== null) {
            return;
        }
        $order->loadMissing(['client', 'location']);
        $error = null;
        if (SmsPhone::normalize($order->client?->phone) === null) {
            $error = 'The customer has no valid phone number.';
        } else {
            try {
                $out = $this->sender->send($business, 'order_ready', $this->readyText($business, $order), [
                    new SmsRecipient($order->client->phone, clientId: $order->client_id, label: $order->client->name),
                ], $by, null, ['customer_order_id' => $order->id]);
                $error = $out->sent === 1 ? null : 'The SMS provider did not accept the message.';
            } catch (SmsException $e) {
                $error = $e->getMessage();
            } catch (Throwable $e) {
                report($e);
                $error = 'The SMS could not be sent.';
            }
        }
        BusinessContext::run($business, fn () => CustomerOrder::whereKey($order->id)->update($error === null
            ? ['ready_sms_at' => now(), 'ready_sms_error' => null]
            : ['ready_sms_error' => mb_substr($error, 0, 255)]));
    }

    /**
     * A debt reminder for one owing order. Throws SmsException when SMS is off or used up, and
     * \InvalidArgumentException for a reason the caller shows (no phone, nothing owed, already today).
     */
    public function remind(CustomerOrder $order, bool $automatic, ?User $by = null, ?Carbon $today = null): SendOutcome
    {
        $today ??= today();
        $business = Business::findOrFail($order->business_id);
        $order->loadMissing(['client', 'location', 'payments']);
        if (! in_array($order->status, CustomerOrder::DEBT, true) || bccomp($order->balance(), '0', 2) <= 0) {
            throw new \InvalidArgumentException('This order owes nothing.');
        }
        if (SmsPhone::normalize($order->client?->phone) === null) {
            throw new \InvalidArgumentException('The customer has no valid phone number.');
        }
        $key = ($automatic ? 'auto' : 'manual').":{$order->id}:{$today->toDateString()}";
        $already = BusinessContext::run($business, fn () => SmsMessage::where('customer_order_id', $order->id)
            ->where('kind', 'debt_reminder')->where('period_key', $key)->whereIn('status', ['pending', 'sent'])->exists());
        if ($already) {
            throw new \InvalidArgumentException('A reminder was already sent for this order today.');
        }

        try {
            return $this->sender->send($business, 'debt_reminder', $this->debtText($business, $order), [
                new SmsRecipient($order->client->phone, clientId: $order->client_id, label: $order->client->name),
            ], $by, $key, ['customer_order_id' => $order->id]);
        } catch (UniqueConstraintViolationException) {
            // Another request sent it at the same moment (sms_messages_debt_reminder_unique): nothing charged twice.
            throw new \InvalidArgumentException('A reminder was already sent for this order today.');
        }
    }

    /** Whether the automatic schedule sends this order a reminder on $today. Run in the business's context. */
    public function autoDue(CustomerOrder $order, Carbon $today): bool
    {
        if (! in_array($order->status, CustomerOrder::DEBT, true) || bccomp($order->balance(), '0', 2) <= 0) {
            return false;
        }
        $first = $order->due_date !== null
            ? Carbon::parse($order->due_date)->startOfDay()
            : Carbon::parse($order->completed_at ?? $order->updated_at)->startOfDay()->addDays(self::NO_DEADLINE_DAYS);
        if ($today->lt($first)) {
            return false;
        }
        // The reminder's own date is in its key: auto:<order>:<Y-m-d>.
        $dates = SmsMessage::where('customer_order_id', $order->id)->where('kind', 'debt_reminder')
            ->where('period_key', 'like', 'auto:%')->where('status', 'sent')->pluck('period_key')
            ->map(fn (string $key) => Carbon::parse(substr($key, strrpos($key, ':') + 1))->startOfDay())->sort()->values();
        if ($dates->count() >= self::AUTO_MAX) {
            return false;
        }
        $last = $dates->last();

        return $last === null || $last->lte($today->copy()->subDays(self::AUTO_EVERY_DAYS));
    }

    public function readyText(Business $b, CustomerOrder $o): string
    {
        $balance = bccomp($o->balance(), '0', 2) > 0 ? 'Balance to pay: TZS '.number_format((float) $o->balance()).'.' : 'Paid in full.';

        return "{$b->displayName()}: your order #{$o->id} is ready for collection at {$o->location?->name}. {$balance}";
    }

    public function debtText(Business $b, CustomerOrder $o): string
    {
        return "{$b->displayName()}: a balance of TZS ".number_format((float) $o->balance())." is due on order #{$o->id}. Please pay at {$o->location?->name}. Thank you.";
    }
}
