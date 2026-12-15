<?php

namespace App\Services\Sms;

use App\Models\Business;
use App\Models\SmsCharge;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Sms\SmsPhone;
use App\Support\Sms\SmsSegments;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Sends one text to a list of recipients and charges the business for it.
 *
 * 1. Phones are normalised to 255XXXXXXXXX; a recipient without one gets a `skipped` row, uncharged.
 * 2. In one transaction that holds the business row lock (so two sends of one business run one at
 *    a time and the second sees the first's charges): the balance is computed, the send is refused
 *    when SMS is disabled or segments x valid recipients exceeds what is left, and `pending` rows
 *    are inserted with their charges (allowance first, then top-ups by oldest period_end).
 * 3. After commit, Beem is called once; accepted rows become `sent` (charges kept), the rest
 *    `failed` (charges deleted, so they are free).
 *
 * Runs as admin in the business's RLS context (BusinessContext::run).
 */
final class SmsSender
{
    /** A `pending` row older than this was interrupted (Beem's own timeout is 15 seconds). */
    public const STALE_MINUTES = 5;

    public function __construct(private readonly BeemClient $beem) {}

    /**
     * @param  list<SmsRecipient>  $to
     * @param  array<string, int>  $link  extra links stored on every row (e.g. ['rent_payment_id' => 5])
     *
     * @throws SmsException when SMS is disabled or not enough is left (nothing written)
     */
    public function send(Business $b, string $kind, string $text, array $to, ?User $by = null, ?string $periodKey = null, array $link = []): SendOutcome
    {
        if (! in_array($kind, SmsMessage::KINDS, true)) {
            throw new InvalidArgumentException("Unknown SMS kind [{$kind}].");
        }

        $segments = SmsSegments::count($text);
        if ($segments === 0) {
            throw new InvalidArgumentException('The SMS text is empty.');
        }

        $planned = array_map(fn (SmsRecipient $r) => [$r, SmsPhone::normalize($r->rawPhone)], array_values($to));
        $validCount = count(array_filter($planned, fn ($p) => $p[1] !== null));

        /** @var array{ids: list<int>, pending: array<int, string>} $claimed */
        $claimed = BusinessContext::run($b, fn () => DB::transaction(function () use ($b, $kind, $text, $planned, $validCount, $segments, $by, $periodKey, $link) {
            // FOR NO KEY UPDATE conflicts with itself and with FOR UPDATE, but not with the FK
            // share locks other inserts of this business take (same lock as Entitlements::lock()).
            $locked = Business::whereKey($b->id)->lock('FOR NO KEY UPDATE')->firstOrFail();

            $balance = SmsBalance::for($locked);
            if (! $balance->enabled) {
                throw SmsException::disabled();
            }

            $needed = $segments * $validCount;
            if ($needed > $balance->left) {
                throw SmsException::notEnough($needed, $balance->left);
            }

            $sources = [['source' => 'allowance', 'entry_id' => null, 'left' => $balance->allowanceLeft()]];
            foreach ($balance->topups as $t) {
                $sources[] = ['source' => 'addon', 'entry_id' => $t['entry_id'], 'left' => $t['left']];
            }

            $ids = [];
            $pending = [];
            foreach ($planned as [$recipient, $phone]) {
                $message = SmsMessage::create($link + [
                    'kind' => $kind,
                    'phone' => $phone,
                    'user_id' => $recipient->userId,
                    'client_id' => $recipient->clientId,
                    'message' => $text,
                    'segments' => $segments,
                    'status' => $phone === null ? 'skipped' : 'pending',
                    'attempts' => 0,
                    'error' => $phone === null ? 'No valid phone number' : null,
                    'sent_by' => $by?->id,
                    'period_key' => $periodKey,
                ]);
                $ids[] = $message->id;

                if ($phone === null) {
                    continue;
                }

                $pending[$message->id] = $phone;
                $need = $segments;
                foreach ($sources as &$source) {
                    $take = min($need, $source['left']);
                    if ($take > 0) {
                        SmsCharge::create([
                            'sms_message_id' => $message->id,
                            'source' => $source['source'],
                            'subscription_entry_id' => $source['entry_id'],
                            'segments' => $take,
                        ]);
                        $source['left'] -= $take;
                        $need -= $take;
                    }
                    if ($need === 0) {
                        break;
                    }
                }
                unset($source);
            }

            return ['ids' => $ids, 'pending' => $pending];
        }));

        $skipped = count($claimed['ids']) - count($claimed['pending']);
        if ($claimed['pending'] === []) {
            return new SendOutcome(0, 0, $skipped, 0, $claimed['ids']);
        }

        $pendingIds = array_keys($claimed['pending']);
        $recipients = array_map(fn (int $id) => ['id' => (string) $id, 'phone' => $claimed['pending'][$id]], $pendingIds);

        try {
            $result = $this->beem->send($text, $recipients);
        } catch (Throwable $e) {
            report($e);
            $result = new BeemResult(false, failedIds: array_column($recipients, 'id'), error: 'Could not reach Beem');
        }

        $acceptedSet = array_flip($result->acceptedIds);
        $accepted = array_values(array_filter($pendingIds, fn (int $id) => isset($acceptedSet[(string) $id])));
        // Anything Beem did not accept (listed as failed or not mentioned) is failed and free.
        $failed = array_values(array_diff($pendingIds, $accepted));

        BusinessContext::run($b, fn () => DB::transaction(function () use ($accepted, $failed, $result) {
            if ($accepted !== []) {
                SmsMessage::whereIn('id', $accepted)->where('status', 'pending')->update([
                    'status' => 'sent',
                    'attempts' => DB::raw('attempts + 1'),
                    'provider_ref' => $result->requestId,
                    'error' => $result->warning,
                ]);
            }
            if ($failed !== []) {
                SmsCharge::whereIn('sms_message_id', $failed)->delete();
                SmsMessage::whereIn('id', $failed)->where('status', 'pending')->update([
                    'status' => 'failed',
                    'attempts' => DB::raw('attempts + 1'),
                    'provider_ref' => $result->requestId,
                    'error' => $result->error ?? 'Not accepted by Beem',
                ]);
            }
        }));

        return new SendOutcome(count($accepted), count($failed), $skipped, count($accepted) * $segments, $claimed['ids']);
    }

    /**
     * Recovers sends interrupted after the claim (process killed before Beem answered): `pending`
     * rows last touched more than STALE_MINUTES ago become `failed` ("Send interrupted",
     * attempts + 1) and their charges are deleted, so the SMS count comes back. A summary
     * expired this way is then retried by sms:send-summaries like any failed one.
     *
     * @return int the number of rows expired
     */
    public function expireStale(Business $b, Carbon $now): int
    {
        $cutoff = $now->copy()->subMinutes(self::STALE_MINUTES)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');

        return BusinessContext::run($b, fn () => DB::transaction(function () use ($cutoff) {
            $ids = SmsMessage::where('status', 'pending')->where('updated_at', '<', $cutoff)
                ->lockForUpdate()->pluck('id')->all();
            if ($ids === []) {
                return 0;
            }

            SmsCharge::whereIn('sms_message_id', $ids)->delete();
            SmsMessage::whereIn('id', $ids)->update([
                'status' => 'failed',
                'error' => 'Send interrupted',
                'attempts' => DB::raw('attempts + 1'),
            ]);

            return count($ids);
        }));
    }
}
