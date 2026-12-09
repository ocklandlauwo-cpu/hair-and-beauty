<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Role;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\Sms\SalesSummary;
use App\Services\Sms\SmsBalance;
use App\Services\Sms\SmsException;
use App\Services\Sms\SmsRecipient;
use App\Services\Sms\SmsSender;
use App\Support\BusinessContext;
use App\Support\Sms\SmsPhone;
use App\Support\Sms\SmsSegments;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Runs every minute. For each business it first expires interrupted sends (SmsSender::expireStale),
 * then, when the business has a summary frequency and SMS is enabled, sends the latest due
 * summary period to each chosen Administrator who still is one, is active and has a phone.
 * Summaries are sent, retried and re-checked only from 07:00 to before 23:00 (Africa/Dar_es_Salaam);
 * outside those hours a run only expires interrupted sends.
 *
 * Per recipient the latest summary row of (period_key, phone) decides:
 *   none                                                      → send
 *   failed, attempts < 3, >= 10 min since it was last touched → send again (new row, attempts carried on)
 *   skipped, still the same day, >= 60 min since              → re-check: send if enough is left,
 *                                                               otherwise only touch the skipped row
 *   pending / sent / anything else                            → nothing
 * Not enough SMS left writes a `skipped` row ("Summary not sent: no SMS left this month.").
 * The partial unique index on pending/sent rows makes a second scheduler process's claim fail,
 * so Beem is called once per summary.
 */
class SendSmsSummariesCommand extends Command
{
    public const MAX_ATTEMPTS = 3;

    public const RETRY_MINUTES = 10;

    public const RECHECK_MINUTES = 60;

    /** Summaries go out from SEND_FROM_HOUR:00 up to (not including) SEND_UNTIL_HOUR:00, local time. */
    public const SEND_FROM_HOUR = SalesSummary::DUE_HOUR;

    public const SEND_UNTIL_HOUR = 23;

    public const SKIPPED_ERROR = 'Summary not sent: no SMS left this month.';

    protected $signature = 'sms:send-summaries';

    protected $description = 'Send the due SMS sales summaries to each business\'s chosen Administrators';

    public function __construct(private readonly SmsSender $sender)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $now = Carbon::now();
        $failed = false;

        // businesses is a platform table (no RLS); every tenant read and write happens in BusinessContext::run.
        foreach (Business::query()->orderBy('id')->get() as $business) {
            try {
                $this->sender->expireStale($business, $now);

                $frequency = $business->settings['sms_summary_frequency'] ?? 'off';
                $period = SalesSummary::periodFor(is_string($frequency) ? $frequency : 'off', $now);
                if ($period !== null && $this->inSendingHours($now)) {
                    $this->sendSummary($business, $period, $now);
                }
            } catch (Throwable $e) {
                $failed = true;
                report($e);
                $this->error("{$business->name}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function inSendingHours(Carbon $now): bool
    {
        $hour = $now->copy()->setTimezone(SmsBalance::TIMEZONE)->hour;

        return $hour >= self::SEND_FROM_HOUR && $hour < self::SEND_UNTIL_HOUR;
    }

    /** @param  array{key: string, from: Carbon, to: Carbon, label: string}  $period */
    private function sendSummary(Business $b, array $period, Carbon $now): void
    {
        if (! SmsBalance::for($b, $now)->enabled) {
            return;
        }

        $recipients = $this->recipients($b);
        if ($recipients === []) {
            return;
        }

        $local = $now->copy()->setTimezone(SmsBalance::TIMEZONE);

        /** @var array<string, SmsMessage|null> $latest */
        $latest = BusinessContext::run($b, fn () => SmsMessage::where('kind', 'summary')
            ->where('period_key', $period['key'])
            ->whereIn('phone', array_map('strval', array_keys($recipients)))
            ->orderByDesc('id')->get()
            ->unique('phone')->keyBy('phone')->all());

        $due = [];          // phone => attempts already made
        $recheck = [];      // skipped rows to touch if still short
        // Phone array keys are digit strings, which PHP stores as ints: cast before strict use.
        foreach (array_keys($recipients) as $phone) {
            $last = $latest[$phone] ?? null;
            $since = $last?->updated_at === null ? null : $last->updated_at->diffInMinutes($now, true);

            if ($last === null) {
                $due[$phone] = 0;
            } elseif ($last->status === 'failed' && $last->attempts < self::MAX_ATTEMPTS && $since >= self::RETRY_MINUTES) {
                $due[$phone] = $last->attempts;
            } elseif ($last->status === 'skipped' && $since >= self::RECHECK_MINUTES
                && $last->updated_at->copy()->setTimezone(SmsBalance::TIMEZONE)->isSameDay($local)) {
                $due[$phone] = $last->attempts;
                $recheck[] = $last->id;
            }
        }

        if ($due === []) {
            return;
        }

        $text = SalesSummary::text($b, $period);
        $to = [];
        foreach (array_keys($due) as $phone) {
            $to[] = new SmsRecipient((string) $phone, userId: $recipients[$phone]->id, label: $recipients[$phone]->name);
        }

        try {
            $outcome = $this->sender->send($b, 'summary', $text, $to, periodKey: $period['key']);
        } catch (UniqueConstraintViolationException) {
            // Another scheduler process claimed this period first: it sends it.
            return;
        } catch (SmsException $e) {
            if ($e->isNotEnough()) {
                $this->skip($b, $period['key'], $text, $due, $recipients, $recheck);
            }

            return;
        }

        // A resend is a new row: carry the earlier attempts onto it.
        BusinessContext::run($b, function () use ($outcome, $due) {
            foreach (SmsMessage::whereIn('id', $outcome->messageIds)->get(['id', 'phone']) as $row) {
                $before = $due[$row->phone] ?? 0;
                if ($before > 0) {
                    SmsMessage::whereKey($row->id)->increment('attempts', $before);
                }
            }
        });

        $this->info("{$b->name}: {$period['key']} sent {$outcome->sent}, failed {$outcome->failed}.");
    }

    /**
     * Writes a `skipped` row for each recipient being sent for the first time (or after a failure);
     * a skipped row being re-checked is only touched, so its hourly re-check moves on.
     *
     * @param  array<string, int>  $due
     * @param  array<string, User>  $recipients
     * @param  list<int>  $recheck
     */
    private function skip(Business $b, string $periodKey, string $text, array $due, array $recipients, array $recheck): void
    {
        BusinessContext::run($b, function () use ($periodKey, $text, $due, $recipients, $recheck) {
            if ($recheck !== []) {
                SmsMessage::whereIn('id', $recheck)->update(['updated_at' => now()]);
            }
            $rechecked = SmsMessage::whereIn('id', $recheck)->pluck('phone')->all();

            foreach ($due as $phone => $attempts) {
                $phone = (string) $phone;
                if (in_array($phone, $rechecked, true)) {
                    continue;
                }
                SmsMessage::create([
                    'kind' => 'summary',
                    'phone' => $phone,
                    'user_id' => $recipients[$phone]->id,
                    'message' => $text,
                    'segments' => SmsSegments::count($text),
                    'status' => 'skipped',
                    'attempts' => $attempts,
                    'error' => self::SKIPPED_ERROR,
                    'period_key' => $periodKey,
                ]);
            }
        });
    }

    /**
     * The chosen recipients who are still active built-in Administrators of this business with a
     * valid phone, one per phone.
     *
     * @return array<string, User> keyed by normalised phone
     */
    private function recipients(Business $b): array
    {
        $ids = array_values(array_filter((array) ($b->settings['sms_summary_recipients'] ?? []), 'is_int'));
        if ($ids === []) {
            return [];
        }

        $users = BusinessContext::run($b, function () use ($b, $ids) {
            $adminRole = Role::where('base_role', 'admin')->where('is_builtin', true)->value('id');

            return $adminRole === null ? collect() : User::where('business_id', $b->id)
                ->whereIn('id', $ids)
                ->where('is_active', true)
                ->where('role_id', $adminRole)
                ->orderBy('id')
                ->get();
        });

        $out = [];
        foreach ($users as $user) {
            $phone = SmsPhone::normalize($user->phone);
            if ($phone !== null && ! isset($out[$phone])) {
                $out[$phone] = $user;
            }
        }

        return $out;
    }
}
