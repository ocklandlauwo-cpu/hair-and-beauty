<?php

namespace App\Support\Subscription;

use App\Models\Business;
use App\Models\SubscriptionEntry;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Single source of truth for a business's access status, derived from its
 * trial date and non-voided subscription/extension entries. All comparisons
 * are by calendar date in Africa/Dar_es_Salaam.
 */
final class AccessStatus
{
    public const TIMEZONE = 'Africa/Dar_es_Salaam';

    public const GRACE_DAYS = 7;

    public const INACTIVE = 'inactive';

    public const TRIAL = 'trial';

    public const ACTIVE = 'active';

    public const GRACE = 'grace';

    public const READ_ONLY = 'read_only';

    private function __construct(
        public readonly string $status,
        public readonly ?Carbon $endsAt,
        public readonly ?Carbon $graceEndsAt,
        public readonly ?int $daysLeft,
    ) {}

    public static function for(Business $b, ?Carbon $today = null): self
    {
        $today = self::day($today ?? now(self::TIMEZONE));
        $endsAt = self::endsAt($b);
        $graceEndsAt = $endsAt?->copy()->addDays(self::GRACE_DAYS);
        $daysLeft = $endsAt ? (int) $today->diffInDays($endsAt, false) : null;

        if (! $b->is_active) {
            $status = self::INACTIVE;
        } elseif ($endsAt === null || $today->gt($graceEndsAt)) {
            $status = self::READ_ONLY;
        } elseif ($today->gt($endsAt)) {
            $status = self::GRACE;
        } elseif (self::hasPaidSubscription($b)) {
            $status = self::ACTIVE;
        } else {
            // endsAt came from the trial (or only from extensions): trial applies
            // only while today is within trial_ends_at itself.
            $trialEnd = self::trialEnd($b);
            $status = $trialEnd && $today->lte($trialEnd) ? self::TRIAL : self::ACTIVE;
        }

        return new self($status, $endsAt, $graceEndsAt, $daysLeft);
    }

    /** Latest of trial_ends_at and non-voided subscription/extension period_end. Add-ons excluded. */
    public static function endsAt(Business $b): ?Carbon
    {
        $dates = self::accessEntries($b)
            ->map(fn (SubscriptionEntry $e) => self::day($e->period_end))
            ->all();

        if ($trial = self::trialEnd($b)) {
            $dates[] = $trial;
        }

        return $dates ? collect($dates)->max() : null;
    }

    public function isWritable(): bool
    {
        return ! in_array($this->status, [self::INACTIVE, self::READ_ONLY], true);
    }

    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'ends_at' => $this->endsAt?->toDateString(),
            'grace_ends_at' => $this->graceEndsAt?->toDateString(),
            'days_left' => $this->daysLeft,
        ];
    }

    private static function hasPaidSubscription(Business $b): bool
    {
        return self::entries($b)->contains(fn (SubscriptionEntry $e) => $e->type === 'subscription');
    }

    /** Non-voided subscription and extension entries. */
    private static function accessEntries(Business $b)
    {
        return self::entries($b)->filter(fn (SubscriptionEntry $e) => in_array($e->type, ['subscription', 'extension'], true));
    }

    /** Non-voided entries; uses the loaded relation when present, otherwise one query. */
    private static function entries(Business $b)
    {
        $entries = $b->relationLoaded('subscriptionEntries')
            ? $b->subscriptionEntries
            : $b->subscriptionEntries()->notVoided()->get();

        return $entries->filter(fn (SubscriptionEntry $e) => $e->voided_at === null && $e->period_end !== null);
    }

    private static function trialEnd(Business $b): ?Carbon
    {
        return $b->trial_ends_at ? self::day($b->trial_ends_at) : null;
    }

    private static function day(CarbonInterface $d): Carbon
    {
        return Carbon::parse($d->format('Y-m-d'), self::TIMEZONE)->startOfDay();
    }
}
