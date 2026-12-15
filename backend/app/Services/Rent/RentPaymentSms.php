<?php

namespace App\Services\Rent;

use App\Models\Business;
use App\Models\RentPayment;
use App\Models\User;
use App\Services\Sms\SmsException;
use App\Services\Sms\SmsRecipient;
use App\Services\Sms\SmsSender;
use App\Support\BusinessContext;

/**
 * The SMS a driver gets when a rent payment is approved (Vehicle V3). Best-effort: it never throws for
 * SMS reasons, so an approval is never undone by a text that could not go. Call outside a transaction.
 *
 * Text (Swahili, after the SRS sample):
 *   "{NAME}: Tumepokea TZS 20,000 kwa MC 123 ABC tarehe 15/12/2026. Risiti RC-000012. Deni TZS 10,000. Asante."
 */
final class RentPaymentSms
{
    public const NAME_MAX = 20;

    public function __construct(private readonly SmsSender $sender) {}

    public static function enabledFor(Business $b): bool
    {
        return (bool) (($b->settings ?? [])['rent_payment_sms'] ?? true);
    }

    public static function text(Business $b, RentPayment $p): string
    {
        $name = mb_substr($b->displayName(), 0, self::NAME_MAX);
        $plate = $p->agreement?->vehicle?->plate_number ?? '';

        $arrears = (float) ($p->arrears_after ?? 0);
        $credit = (float) ($p->credit_after ?? 0);
        $balance = match (true) {
            $p->arrears_after === null => '',
            $arrears > 0 => 'Deni TZS '.self::money($arrears).'. ',
            $credit > 0 => 'Salio la mbele TZS '.self::money($credit).'. ',
            default => 'Hakuna deni. ',
        };

        return "{$name}: Tumepokea TZS ".self::money((float) $p->amount)." kwa {$plate} tarehe "
            .$p->paid_on->format('d/m/Y').". Risiti {$p->receipt_no}. {$balance}Asante.";
    }

    /**
     * Sends the payment SMS to the driver.
     *
     * @return array{status: string, message: ?string} status: sent | failed | skipped | off | not_sent
     */
    public function send(RentPayment $p, ?User $by = null): array
    {
        $b = Business::findOrFail(BusinessContext::id());
        if (! self::enabledFor($b)) {
            return ['status' => 'off', 'message' => null];
        }

        $p->loadMissing(['driver', 'agreement.vehicle']);
        $recipient = new SmsRecipient($p->driver?->phone, label: (string) $p->driver?->full_name);

        try {
            $out = $this->sender->send($b, 'rent_payment', self::text($b, $p), [$recipient], $by, link: ['rent_payment_id' => $p->id]);
        } catch (SmsException $e) {
            return ['status' => 'not_sent', 'message' => 'The SMS was not sent: '.$e->getMessage()];
        }

        return match (true) {
            $out->sent > 0 => ['status' => 'sent', 'message' => null],
            $out->skipped > 0 => ['status' => 'skipped', 'message' => 'The SMS was not sent: the driver has no valid phone number.'],
            default => ['status' => 'failed', 'message' => 'The SMS could not be sent. You can try again from the agreement page.'],
        };
    }

    private static function money(float $amount): string
    {
        return number_format(round($amount), 0, '.', ',');
    }
}
