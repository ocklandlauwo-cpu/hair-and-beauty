<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\RentalTerm;
use App\Models\RentalVehicleChange;
use App\Models\RentPayment;
use App\Models\RentSuspension;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Computed rent position of agreements (nothing stored): loads terms, counted (approved, not voided) payment totals and
 * paused days in a fixed number of queries and runs RentSchedule. Money comes back in shillings (float):
 * periods carry due/paid, totals due_to_date/paid/arrears/credit.
 */
class RentLedger
{
    public static function for(RentalAgreement $agreement, ?string $today = null): array
    {
        return self::forMany(new Collection([$agreement]), $today)[$agreement->id];
    }

    /**
     * @param  Collection<int, RentalAgreement>  $agreements
     * @return array<int, array> agreement id => ledger
     */
    public static function forMany(Collection $agreements, ?string $today = null): array
    {
        if ($agreements->isEmpty()) {
            return [];
        }
        $today ??= Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
        $ids = $agreements->pluck('id')->all();

        $terms = RentalTerm::whereIn('rental_agreement_id', $ids)
            ->orderBy('effective_from')->orderBy('id')
            ->get()->groupBy('rental_agreement_id');

        $paid = RentPayment::whereIn('rental_agreement_id', $ids)->counted()
            ->groupBy('rental_agreement_id')
            ->selectRaw('rental_agreement_id, SUM(amount) AS total')
            ->pluck('total', 'rental_agreement_id');

        // Days after today are not known yet, so paused days stop at today.
        $from = $agreements->min(fn (RentalAgreement $a) => $a->starts_on->toDateString());
        $segments = self::vehicleSegments($agreements, $today);
        $vehicleIds = collect($segments)->flatten(1)->pluck('vehicle_id')->unique()->values()->all();
        $vehiclePaused = PausedDays::forVehicles($vehicleIds, $from, $today);
        $suspended = self::suspendedDays($ids, $today);

        $result = [];
        foreach ($agreements as $a) {
            $termRows = ($terms[$a->id] ?? collect())->map(fn (RentalTerm $t) => [
                'id' => $t->id,
                'effective_from' => $t->effective_from->toDateString(),
                'frequency' => $t->frequency,
                'amount_cents' => self::cents($t->amount),
                'due_weekday' => $t->due_weekday,
                'due_day' => $t->due_day,
                'grace_days' => $t->grace_days,
            ])->values()->all();
            $cap = $a->kind === 'rent_to_own'
                ? self::cents($a->contract_total) - self::cents($a->purchase_deposit ?? '0')
                : null;
            $schedule = RentSchedule::build(
                $termRows,
                $a->starts_on->toDateString(),
                $a->ends_on?->toDateString(),
                self::pausedFor($segments[$a->id], $vehiclePaused, $suspended[$a->id] ?? []),
                self::cents($paid[$a->id] ?? '0'),
                $today,
                $cap,
            );
            $result[$a->id] = self::toShillings($schedule, $a, $termRows);
        }

        return $result;
    }

    /**
     * The vehicle the driver had on each stretch of the agreement (V4 replacements): the first
     * change's from-vehicle until the day before it, then each to-vehicle from its changed_on.
     *
     * @return array<int, list<array{vehicle_id: int, from: string, to: string}>> agreement id => segments
     */
    public static function vehicleSegments(Collection $agreements, string $today): array
    {
        $changes = RentalVehicleChange::whereIn('rental_agreement_id', $agreements->pluck('id')->all())
            ->orderBy('changed_on')->get()->groupBy('rental_agreement_id');

        $result = [];
        foreach ($agreements as $a) {
            $start = $a->starts_on->toDateString();
            $list = $changes[$a->id] ?? collect();
            if ($list->isEmpty()) {
                $result[$a->id] = [['vehicle_id' => (int) $a->vehicle_id, 'from' => $start, 'to' => $today]];

                continue;
            }
            $segments = [];
            $vehicle = (int) $list->first()->from_vehicle_id;
            foreach ($list as $c) {
                $changedOn = $c->changed_on->toDateString();
                $segments[] = ['vehicle_id' => $vehicle, 'from' => $start, 'to' => self::dayBefore($changedOn)];
                $vehicle = (int) $c->to_vehicle_id;
                $start = $changedOn;
            }
            $segments[] = ['vehicle_id' => $vehicle, 'from' => $start, 'to' => $today];
            $result[$a->id] = $segments;
        }

        return $result;
    }

    /**
     * Days of approved suspensions, up to today.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, true>> agreement id => [Y-m-d => true]
     */
    private static function suspendedDays(array $ids, string $today): array
    {
        $result = [];
        $rows = RentSuspension::whereIn('rental_agreement_id', $ids)->inEffect()
            ->where('starts_on', '<=', $today)->get(['rental_agreement_id', 'starts_on', 'ends_on']);
        foreach ($rows as $s) {
            $end = min($s->ends_on->toDateString(), $today);
            for ($d = $s->starts_on->toImmutable(); $d->toDateString() <= $end; $d = $d->addDay()) {
                $result[$s->rental_agreement_id][$d->toDateString()] = true;
            }
        }

        return $result;
    }

    /** Vehicle paused days within each segment, plus suspended days (a day counts once). */
    private static function pausedFor(array $segments, array $vehiclePaused, array $suspended): array
    {
        $days = $suspended;
        foreach ($segments as $seg) {
            foreach ($vehiclePaused[$seg['vehicle_id']] ?? [] as $day => $_) {
                if ($day >= $seg['from'] && $day <= $seg['to']) {
                    $days[$day] = true;
                }
            }
        }

        return $days;
    }

    private static function dayBefore(string $date): string
    {
        return (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d');
    }

    /**
     * Money in shillings. Rent-to-own agreements also get contract_total, remaining, overpaid, paid_off and
     * expected_payoff_on: the due date on which scheduled instalments reach the total at the latest term's
     * amount (no future pauses assumed); null when paid off, or for plain rent.
     */
    private static function toShillings(array $schedule, ?RentalAgreement $a = null, array $termRows = []): array
    {
        $periods = array_map(fn (array $p) => [
            'term_id' => $p['term_id'], 'start' => $p['start'], 'end' => $p['end'], 'due_on' => $p['due_on'],
            'days' => $p['days'], 'paused_days' => $p['paused_days'],
            'due' => $p['due_cents'] / 100.0, 'paid' => $p['paid_cents'] / 100.0,
            'status' => $p['status'], 'grace_days' => $p['grace_days'],
        ], $schedule['periods']);
        $t = $schedule['totals'];

        return ['periods' => $periods, 'totals' => [
            'due_to_date' => $t['due_to_date_cents'] / 100.0,
            'paid' => $t['paid_cents'] / 100.0,
            'arrears' => $t['arrears_cents'] / 100.0,
            'credit' => $t['credit_cents'] / 100.0,
            'days_overdue' => $t['days_overdue'],
            'oldest_unpaid_due_on' => $t['oldest_unpaid_due_on'],
        ] + (isset($t['cap_cents']) ? self::contractTotals($t, $a, $termRows) : [])];
    }

    private static function contractTotals(array $t, ?RentalAgreement $a, array $termRows): array
    {
        $paidOff = $t['remaining_cents'] === 0;
        $expected = null;
        if (! $paidOff && $a !== null && $a->status === 'active') {
            if ($t['cap_reached']) {
                // Every instalment is already scheduled: the last one's due date.
                $expected = $t['last_period_end'];
            } elseif ($termRows !== []) {
                $term = $termRows[count($termRows) - 1];
                $left = $t['cap_cents'] - $t['scheduled_cents'];
                $periods = (int) ceil($left / max(1, $term['amount_cents']));
                $base = $t['last_period_end'] ?? (new \DateTimeImmutable($a->starts_on->toDateString()))->modify('-1 day')->format('Y-m-d');
                $expected = $term['frequency'] === 'monthly'
                    // Whole months after the last due date, on the same due day.
                    ? RentSchedule::addMonths($base, $periods, (int) $term['due_day'])
                    : (new \DateTimeImmutable($base))->modify('+'.($periods * ($term['frequency'] === 'weekly' ? 7 : 1)).' days')->format('Y-m-d');
            }
        }

        return [
            'contract_total' => $a ? (float) $a->contract_total : $t['cap_cents'] / 100.0,
            'purchase_deposit' => $a ? (float) $a->purchase_deposit : 0.0,
            'remaining' => $t['remaining_cents'] / 100.0,
            'overpaid' => $t['overpaid_cents'] / 100.0,
            'paid_off' => $paidOff,
            'expected_payoff_on' => $expected,
        ];
    }

    /** "70000.00" (numeric(18,2) as text) to integer cents without float error. */
    private static function cents(string|int|float $amount): int
    {
        $s = is_string($amount) ? $amount : number_format((float) $amount, 2, '.', '');
        [$whole, $fraction] = array_pad(explode('.', $s, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
