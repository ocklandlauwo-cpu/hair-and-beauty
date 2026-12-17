<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

uses(TestCase::class, DatabaseTransactions::class)->in('Feature');
uses(TestCase::class)->in('Unit');

/**
 * Marks $b as having paid for its plan through its current end date (trial_ends_at), so tests
 * about plan allowances see the plan itself: a business that never paid is capped at the
 * smallest plan (SRS decision 2). Access dates are unchanged; only "has paid" becomes true.
 */
function paidThroughTrialEnd(App\Models\Business $b): App\Models\Business
{
    if ($b->plan_id !== null && $b->trial_ends_at !== null) {
        $end = $b->trial_ends_at->toDateString();
        App\Models\SubscriptionEntry::create([
            'business_id' => $b->id, 'type' => 'subscription', 'plan_id' => $b->plan_id, 'billing_cycle' => 'monthly',
            'period_start' => min('2026-01-01', $end), 'period_end' => $end,
            'amount' => 1, 'payment_method' => 'cash', 'paid_at' => min('2026-01-01', $end),
        ]);
    }

    return $b;
}
