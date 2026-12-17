<?php

use App\Services\Rent\RentSchedule;

/* Vehicle V2, Task 2: the pure rent calculation (no DB). Money in cents. November 2026: Sun 1, Sat 7, Sat 14. */

function rsDaily(int $shillings, string $from = '2026-11-01', int $grace = 0, int $id = 1): array
{
    return ['id' => $id, 'effective_from' => $from, 'frequency' => 'daily', 'amount_cents' => $shillings * 100, 'due_weekday' => null, 'grace_days' => $grace];
}

function rsWeekly(int $shillings, string $from, int $dueWeekday = 6, int $grace = 0, int $id = 1): array
{
    return ['id' => $id, 'effective_from' => $from, 'frequency' => 'weekly', 'amount_cents' => $shillings * 100, 'due_weekday' => $dueWeekday, 'grace_days' => $grace];
}

/** @param list<string> $dates */
function rsPaused(array $dates): array
{
    return array_fill_keys($dates, true);
}

it('srs_rental_example', function () {
    $r = RentSchedule::build([rsDaily(15000)], '2026-11-01', '2026-11-30', [], 40000000, '2026-12-01');

    expect($r['periods'])->toHaveCount(30)
        ->and($r['totals']['due_to_date_cents'])->toBe(45000000)
        ->and($r['totals']['paid_cents'])->toBe(40000000)
        ->and($r['totals']['arrears_cents'])->toBe(5000000)
        ->and($r['totals']['credit_cents'])->toBe(0);
});

it('srs_example_on_day_30', function () {
    $r = RentSchedule::build([rsDaily(15000)], '2026-11-01', null, [], 40000000, '2026-11-30');

    expect($r['periods'])->toHaveCount(30)
        ->and($r['totals']['due_to_date_cents'])->toBe(45000000)
        ->and($r['totals']['arrears_cents'])->toBe(3500000)
        ->and($r['totals']['credit_cents'])->toBe(0);
});

it('weekly_two_paused_days', function () {
    $r = RentSchedule::build([rsWeekly(70000, '2026-11-08')], '2026-11-08', null, rsPaused(['2026-11-10', '2026-11-11']), 0, '2026-11-14');

    expect($r['periods'])->toHaveCount(1)
        ->and($r['periods'][0])->toMatchArray(['start' => '2026-11-08', 'end' => '2026-11-14', 'due_on' => '2026-11-14', 'days' => 7, 'paused_days' => 2, 'due_cents' => 5000000, 'status' => 'unpaid']);
});

it('first_week_prorated', function () {
    $r = RentSchedule::build([rsWeekly(70000, '2026-11-04')], '2026-11-04', null, [], 0, '2026-11-07');

    expect($r['periods'][0])->toMatchArray(['start' => '2026-11-04', 'end' => '2026-11-07', 'due_on' => '2026-11-07', 'days' => 4, 'due_cents' => 4000000]);
});

it('last_week_prorated_on_end', function () {
    $r = RentSchedule::build([rsWeekly(70000, '2026-11-08')], '2026-11-08', '2026-11-17', [], 0, '2026-11-20');

    expect($r['periods'])->toHaveCount(2)
        ->and($r['periods'][1])->toMatchArray(['start' => '2026-11-15', 'end' => '2026-11-17', 'due_on' => '2026-11-17', 'days' => 3, 'due_cents' => 3000000, 'status' => 'unpaid'])
        ->and($r['totals']['due_to_date_cents'])->toBe(10000000);
});

it('fully_paused_week', function () {
    $week = ['2026-11-08', '2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13', '2026-11-14'];
    $r = RentSchedule::build([rsWeekly(70000, '2026-11-08')], '2026-11-08', null, rsPaused($week), 0, '2026-11-15');

    expect($r['periods'][0])->toMatchArray(['paused_days' => 7, 'due_cents' => 0, 'paid_cents' => 0, 'status' => 'paused'])
        ->and($r['totals']['arrears_cents'])->toBe(0)
        ->and($r['totals']['days_overdue'])->toBe(0)
        ->and($r['totals']['oldest_unpaid_due_on'])->toBeNull();
});

it('rounding_half_up', function () {
    // Thu 12 to Sat 14: 3 days of 50,000 / 7 = 21,428.57 -> 21,429
    $r = RentSchedule::build([rsWeekly(50000, '2026-11-12')], '2026-11-12', null, [], 0, '2026-11-14');

    expect($r['periods'][0]['days'])->toBe(3)
        ->and($r['periods'][0]['due_cents'])->toBe(2142900);
});

it('due_today_counts_and_is_not_arrears', function () {
    $throughYesterday = RentSchedule::build([rsDaily(15000)], '2026-11-01', null, [], 13500000, '2026-11-10');

    expect($throughYesterday['periods'])->toHaveCount(10)
        ->and($throughYesterday['totals'])->toMatchArray(['due_to_date_cents' => 15000000, 'arrears_cents' => 0, 'days_overdue' => 0, 'credit_cents' => 0, 'oldest_unpaid_due_on' => '2026-11-10'])
        ->and($throughYesterday['periods'][9]['status'])->toBe('unpaid')
        ->and($throughYesterday['periods'][8]['status'])->toBe('paid');

    $throughToday = RentSchedule::build([rsDaily(15000)], '2026-11-01', null, [], 15000000, '2026-11-10');

    expect($throughToday['totals']['credit_cents'])->toBe(0)
        ->and($throughToday['totals']['arrears_cents'])->toBe(0)
        ->and($throughToday['periods'][9]['status'])->toBe('paid');
});

it('grace_delays_arrears_not_days_overdue_origin', function () {
    $terms = [rsWeekly(70000, '2026-11-08', 6, 3)];

    $pastGrace = RentSchedule::build($terms, '2026-11-08', null, [], 0, '2026-11-19');
    expect($pastGrace['totals'])->toMatchArray(['arrears_cents' => 7000000, 'days_overdue' => 5, 'oldest_unpaid_due_on' => '2026-11-14'])
        ->and($pastGrace['periods'][0]['grace_days'])->toBe(3)
        ->and($pastGrace['periods'][1]['status'])->toBe('current');

    $inGrace = RentSchedule::build($terms, '2026-11-08', null, [], 0, '2026-11-16');
    expect($inGrace['totals'])->toMatchArray(['due_to_date_cents' => 7000000, 'arrears_cents' => 0, 'days_overdue' => 0]);
});

it('partial payment marks the period partial', function () {
    $r = RentSchedule::build([rsDaily(15000)], '2026-11-01', null, [], 2000000, '2026-11-03');

    expect(array_column($r['periods'], 'status'))->toBe(['paid', 'partial', 'unpaid'])
        ->and($r['periods'][1]['paid_cents'])->toBe(500000)
        ->and($r['totals'])->toMatchArray(['arrears_cents' => 1000000, 'days_overdue' => 1, 'oldest_unpaid_due_on' => '2026-11-02']);
});

it('advance_payment', function () {
    $r = RentSchedule::build([rsWeekly(70000, '2026-11-08')], '2026-11-08', null, [], 10000000, '2026-11-17');

    expect($r['periods'])->toHaveCount(2)
        ->and($r['periods'][0])->toMatchArray(['status' => 'paid', 'paid_cents' => 7000000])
        ->and($r['periods'][1])->toMatchArray(['status' => 'current', 'paid_cents' => 3000000, 'due_on' => '2026-11-21'])
        ->and($r['totals'])->toMatchArray(['due_to_date_cents' => 7000000, 'paid_cents' => 10000000, 'arrears_cents' => 0, 'credit_cents' => 3000000, 'days_overdue' => 0]);
});

it('term_change_segments', function () {
    $terms = [rsWeekly(70000, '2026-11-01', 6, 0, 1), rsWeekly(84000, '2026-11-15', 6, 0, 2)];
    $r = RentSchedule::build($terms, '2026-11-01', null, [], 0, '2026-11-28');

    expect(array_map(fn ($p) => [$p['start'], $p['end'], $p['term_id'], $p['due_cents']], $r['periods']))->toBe([
        ['2026-11-01', '2026-11-07', 1, 7000000],
        ['2026-11-08', '2026-11-14', 1, 7000000],
        ['2026-11-15', '2026-11-21', 2, 8400000],
        ['2026-11-22', '2026-11-28', 2, 8400000],
    ])->and($r['totals']['due_to_date_cents'])->toBe(30800000);
});

it('daily_to_weekly_change', function () {
    $terms = [rsDaily(10000, '2026-11-01', 0, 1), rsWeekly(70000, '2026-11-05', 6, 0, 2)];
    $r = RentSchedule::build($terms, '2026-11-01', null, [], 0, '2026-11-14');

    expect(array_map(fn ($p) => [$p['start'], $p['end'], $p['days'], $p['due_cents']], $r['periods']))->toBe([
        ['2026-11-01', '2026-11-01', 1, 1000000],
        ['2026-11-02', '2026-11-02', 1, 1000000],
        ['2026-11-03', '2026-11-03', 1, 1000000],
        ['2026-11-04', '2026-11-04', 1, 1000000],
        ['2026-11-05', '2026-11-07', 3, 3000000],
        ['2026-11-08', '2026-11-14', 7, 7000000],
    ]);
});

it('stops at the period containing today when the agreement is open', function () {
    $r = RentSchedule::build([rsWeekly(70000, '2026-11-08')], '2026-11-08', null, [], 0, '2026-11-08');

    expect($r['periods'])->toHaveCount(1)
        ->and($r['periods'][0])->toMatchArray(['end' => '2026-11-14', 'status' => 'current'])
        ->and($r['totals']['due_to_date_cents'])->toBe(0);
});

it('returns no periods before the start', function () {
    $r = RentSchedule::build([rsDaily(15000, '2026-11-10')], '2026-11-10', null, [], 0, '2026-11-09');

    expect($r['periods'])->toBe([])
        ->and($r['totals']['due_to_date_cents'])->toBe(0);
});

/* Monthly rent (17 Dec 2026). 2026 is not a leap year; 2028 is. */

function rsMonthly(int $shillings, string $from, int $dueDay, int $grace = 0, int $id = 1): array
{
    return ['id' => $id, 'effective_from' => $from, 'frequency' => 'monthly', 'amount_cents' => $shillings * 100, 'due_weekday' => null, 'due_day' => $dueDay, 'grace_days' => $grace];
}

it('monthly_full_month_owes_the_amount', function () {
    $r = RentSchedule::build([rsMonthly(300000, '2026-11-16', 15)], '2026-11-16', null, [], 0, '2026-12-15');

    expect($r['periods'])->toHaveCount(1)
        ->and($r['periods'][0])->toMatchArray(['start' => '2026-11-16', 'end' => '2026-12-15', 'due_on' => '2026-12-15', 'days' => 30, 'due_cents' => 30000000, 'status' => 'unpaid']);
});

it('monthly_first_partial_month_is_prorated_by_its_natural_length', function () {
    // 1-15 Nov: 15 days of the 31-day month 16 Oct - 15 Nov: 300,000 x 15 / 31 = 145,161.29 -> 145,161.
    $r = RentSchedule::build([rsMonthly(300000, '2026-11-01', 15)], '2026-11-01', null, [], 0, '2026-11-15');

    expect($r['periods'][0])->toMatchArray(['start' => '2026-11-01', 'end' => '2026-11-15', 'days' => 15, 'due_cents' => 14516100]);
});

it('monthly_due_day_31_falls_on_the_last_day_of_short_months', function () {
    $r = RentSchedule::build([rsMonthly(300000, '2026-01-01', 31)], '2026-01-01', null, [], 0, '2026-05-31');

    expect(array_column($r['periods'], 'due_on'))->toBe(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31'])
        ->and(array_column($r['periods'], 'due_cents'))->toBe([30000000, 30000000, 30000000, 30000000, 30000000]);

    $leap = RentSchedule::build([rsMonthly(300000, '2028-02-01', 30)], '2028-02-01', null, [], 0, '2028-03-30');
    expect(array_column($leap['periods'], 'due_on'))->toBe(['2028-02-29', '2028-03-30'])
        ->and($leap['periods'][0]['due_cents'])->toBe(29000000)  // 1-29 Feb: 29 of the 30 days 31 Jan - 29 Feb
        ->and($leap['periods'][1]['days'])->toBe(30);
});

it('monthly_paused_days_reduce_the_period', function () {
    $r = RentSchedule::build([rsMonthly(300000, '2026-11-16', 15)], '2026-11-16', null, rsPaused(['2026-11-20', '2026-11-21', '2026-11-22']), 0, '2026-12-15');

    expect($r['periods'][0])->toMatchArray(['paused_days' => 3, 'due_cents' => 27000000]);
});

it('monthly_end_mid_month_is_prorated', function () {
    $r = RentSchedule::build([rsMonthly(300000, '2026-11-16', 15)], '2026-11-16', '2026-11-30', [], 0, '2026-12-20');

    expect($r['periods'])->toHaveCount(1)
        ->and($r['periods'][0])->toMatchArray(['end' => '2026-11-30', 'due_on' => '2026-11-30', 'days' => 15, 'due_cents' => 15000000])
        ->and($r['totals']['arrears_cents'])->toBe(15000000);
});

it('monthly_grace_and_arrears', function () {
    $term = [rsMonthly(300000, '2026-11-16', 15, 3)];

    $inGrace = RentSchedule::build($term, '2026-11-16', null, [], 0, '2026-12-18');
    expect($inGrace['totals']['arrears_cents'])->toBe(0)
        ->and($inGrace['totals']['due_to_date_cents'])->toBe(30000000);

    $late = RentSchedule::build($term, '2026-11-16', null, [], 10000000, '2026-12-19');
    expect($late['totals']['arrears_cents'])->toBe(20000000)
        ->and($late['totals']['days_overdue'])->toBe(4)
        ->and($late['periods'][0]['status'])->toBe('partial');
});

it('daily_to_monthly_term_change', function () {
    $r = RentSchedule::build([rsDaily(10000, '2026-11-01'), rsMonthly(300000, '2026-11-11', 10, 0, 2)], '2026-11-01', null, [], 0, '2026-12-10');

    expect($r['periods'])->toHaveCount(11)
        ->and($r['periods'][10])->toMatchArray(['term_id' => 2, 'start' => '2026-11-11', 'end' => '2026-12-10', 'days' => 30, 'due_cents' => 30000000]);
});
