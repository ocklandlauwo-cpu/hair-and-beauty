<?php

namespace App\Support\Subscription;

use Carbon\Carbon;

/** Calendar-date arithmetic for subscription periods, in Africa/Dar_es_Salaam. */
final class SubscriptionPeriod
{
    public static function today(): Carbon
    {
        return Carbon::now(AccessStatus::TIMEZONE)->startOfDay();
    }

    public static function parse(string $date): Carbon
    {
        return Carbon::parse($date, AccessStatus::TIMEZONE)->startOfDay();
    }

    /** Last day of a period starting on $start: + 1 month − 1 day (monthly) or + 12 months − 1 day (annual). */
    public static function end(Carbon $start, string $billingCycle): Carbon
    {
        return $billingCycle === 'annual'
            ? $start->copy()->addYearNoOverflow()->subDay()
            : $start->copy()->addMonthNoOverflow()->subDay();
    }
}
