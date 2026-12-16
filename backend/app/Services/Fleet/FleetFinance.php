<?php

namespace App\Services\Fleet;

use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Models\Vehicle;
use App\Models\VehicleExpense;
use App\Services\Rent\RentLedger;
use App\Services\Rent\RentReconciliations;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Money figures of a vehicle business for the V6 dashboard and reports. Built on the same rules as the
 * Rent page and V4 reconciliation (RentLedger, RentReconciliations::figures), so the numbers agree:
 * collected = approved, not voided payments by paid_on; expenses = business-borne, not voided.
 *
 * A payment counts for the vehicle the driver had on the payment date (V4 vehicle timeline); before the
 * first stretch it counts for the first vehicle, after the last for the last.
 */
class FleetFinance
{
    public const AGING_BUCKETS = ['1-7' => [1, 7], '8-30' => [8, 30], '31-60' => [31, 60], '60+' => [61, PHP_INT_MAX]];

    public static function today(): string
    {
        return Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
    }

    /** Rent that fell due in the range (as V4 reconciliation). */
    public static function expected(string $from, string $to): float
    {
        return RentReconciliations::figures($from, $to)['expected'];
    }

    public static function collected(string $from, string $to): float
    {
        return round((float) RentPayment::counted()->whereBetween('paid_on', [$from, $to])->sum('amount'), 2);
    }

    /** Business-borne, not voided expenses in the range. */
    public static function expenses(string $from, string $to): float
    {
        return round((float) self::expenseQuery($from, $to)->sum('amount'), 2);
    }

    private static function expenseQuery(string $from, string $to)
    {
        return VehicleExpense::whereNull('voided_at')->where('borne_by', 'business')->whereBetween('spent_on', [$from, $to]);
    }

    /** @return array<int, float> vehicle id => approved rent collected in the range */
    public static function collectedByVehicle(string $from, string $to): array
    {
        $payments = RentPayment::counted()->whereBetween('paid_on', [$from, $to])->get(['rental_agreement_id', 'paid_on', 'amount']);
        if ($payments->isEmpty()) {
            return [];
        }
        $agreements = RentalAgreement::whereIn('id', $payments->pluck('rental_agreement_id')->unique()->all())->get();
        $segments = RentLedger::vehicleSegments($agreements, self::today());

        $result = [];
        foreach ($payments as $p) {
            $vehicleId = self::vehicleOn($segments[$p->rental_agreement_id] ?? [], $p->paid_on->toDateString());
            if ($vehicleId !== null) {
                $result[$vehicleId] = round(($result[$vehicleId] ?? 0) + (float) $p->amount, 2);
            }
        }

        return $result;
    }

    /** @param  list<array{vehicle_id: int, from: string, to: string}>  $segments */
    public static function vehicleOn(array $segments, string $date): ?int
    {
        if ($segments === []) {
            return null;
        }
        foreach ($segments as $s) {
            if ($date >= $s['from'] && $date <= $s['to']) {
                return $s['vehicle_id'];
            }
        }

        return $date < $segments[0]['from'] ? $segments[0]['vehicle_id'] : $segments[count($segments) - 1]['vehicle_id'];
    }

    /** @return array<int|string, float> vehicle id (or '' for the whole business) => business expenses in the range */
    public static function expensesByVehicle(string $from, string $to): array
    {
        return self::expenseQuery($from, $to)->groupBy('vehicle_id')->selectRaw('vehicle_id, SUM(amount) AS total')->get()
            ->mapWithKeys(fn ($r) => [($r->vehicle_id ?? '') => round((float) $r->total, 2)])->all();
    }

    /** Rent-to-own: what is still to be paid on active contracts (SRS FR-17 "remaining contract balances"). */
    public static function remainingToOwn(): float
    {
        $agreements = RentalAgreement::with('terms')->where('kind', 'rent_to_own')->where('status', 'active')->get();

        return round(array_sum(array_map(fn ($l) => $l['totals']['remaining'] ?? 0, RentLedger::forMany($agreements))), 2);
    }

    /** @return array<int, float> vehicle id => current arrears of the agreements it is the current vehicle of */
    public static function arrearsByVehicle(): array
    {
        $agreements = RentalAgreement::with('terms')->get();
        $ledgers = RentLedger::forMany($agreements);
        $result = [];
        foreach ($agreements as $a) {
            $arrears = $ledgers[$a->id]['totals']['arrears'];
            if ($arrears > 0) {
                $result[$a->vehicle_id] = round(($result[$a->vehicle_id] ?? 0) + $arrears, 2);
            }
        }

        return $result;
    }

    /**
     * Per vehicle: rent collected and business expenses in the range, net, and arrears now; plus a
     * "whole business" row for expenses without a vehicle. Sorted by net, highest first.
     *
     * @return list<array{vehicle: ?array, collected: float, expenses: float, net: float, arrears: float}>
     */
    public static function performance(string $from, string $to, ?int $vehicleId = null): array
    {
        $collected = self::collectedByVehicle($from, $to);
        $expenses = self::expensesByVehicle($from, $to);
        $arrears = self::arrearsByVehicle();

        $rows = Vehicle::orderBy('plate_number')->when($vehicleId, fn ($q, $v) => $q->whereKey($v))->get(['id', 'plate_number', 'status'])
            ->map(function (Vehicle $v) use ($collected, $expenses, $arrears) {
                $c = $collected[$v->id] ?? 0.0;
                $e = $expenses[$v->id] ?? 0.0;

                return [
                    'vehicle' => ['id' => $v->id, 'plate_number' => $v->plate_number, 'status' => $v->status],
                    'collected' => $c, 'expenses' => $e, 'net' => round($c - $e, 2), 'arrears' => $arrears[$v->id] ?? 0.0,
                ];
            })
            ->sort(fn ($x, $y) => [$y['net'], $x['vehicle']['plate_number']] <=> [$x['net'], $y['vehicle']['plate_number']])
            ->values()->all();

        if ($vehicleId === null && isset($expenses[''])) {
            $rows[] = ['vehicle' => null, 'collected' => 0.0, 'expenses' => $expenses[''], 'net' => -$expenses[''], 'arrears' => 0.0];
        }

        return $rows;
    }

    /**
     * Collected and business expenses per calendar month, oldest first, ending with the current month.
     *
     * @return list<array{month: string, collected: float, expenses: float}>
     */
    public static function monthlyTrend(int $months = 6): array
    {
        $today = CarbonImmutable::parse(self::today());
        $result = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $start = $today->startOfMonth()->subMonthsNoOverflow($i);
            $end = $i === 0 ? $today : $start->endOfMonth();
            $result[] = [
                'month' => $start->format('Y-m'),
                'collected' => self::collected($start->toDateString(), $end->toDateString()),
                'expenses' => self::expenses($start->toDateString(), $end->toDateString()),
            ];
        }

        return $result;
    }

    /**
     * Arrears by age: per agreement owing money now, the unpaid part of each period past its grace,
     * bucketed by days since its due date. Bucket totals add up to the agreement's arrears.
     *
     * @return list<array{agreement_id: int, driver: ?array, vehicle: ?array, status: string, buckets: array<string, float>, total: float, oldest_due_on: ?string}>
     */
    public static function aging(?int $vehicleId = null, ?int $driverId = null): array
    {
        $today = self::today();
        $agreements = RentalAgreement::with(['terms', 'driver:id,full_name,phone', 'vehicle:id,plate_number'])
            ->when($vehicleId, fn ($q, $v) => $q->where('vehicle_id', $v))
            ->when($driverId, fn ($q, $v) => $q->where('driver_id', $v))
            ->get();
        $ledgers = RentLedger::forMany($agreements, $today);

        $rows = [];
        foreach ($agreements as $a) {
            $ledger = $ledgers[$a->id];
            if ($ledger['totals']['arrears'] <= 0) {
                continue;
            }
            $buckets = array_fill_keys(array_keys(self::AGING_BUCKETS), 0.0);
            $oldest = null;
            foreach ($ledger['periods'] as $p) {
                $pastGrace = CarbonImmutable::parse($p['due_on'])->addDays($p['grace_days'])->toDateString() < $today;
                $unpaid = round($p['due'] - $p['paid'], 2);
                if (! $pastGrace || $unpaid <= 0) {
                    continue;
                }
                $days = (int) CarbonImmutable::parse($p['due_on'])->diffInDays(CarbonImmutable::parse($today));
                foreach (self::AGING_BUCKETS as $key => [$min, $max]) {
                    if ($days >= $min && $days <= $max) {
                        $buckets[$key] = round($buckets[$key] + $unpaid, 2);
                    }
                }
                $oldest = $oldest === null || $p['due_on'] < $oldest ? $p['due_on'] : $oldest;
            }
            $rows[] = [
                'agreement_id' => $a->id,
                'driver' => $a->driver ? ['id' => $a->driver->id, 'full_name' => $a->driver->full_name, 'phone' => $a->driver->phone] : null,
                'vehicle' => $a->vehicle ? ['id' => $a->vehicle->id, 'plate_number' => $a->vehicle->plate_number] : null,
                'status' => $a->status,
                'buckets' => $buckets,
                'total' => $ledger['totals']['arrears'],
                'oldest_due_on' => $oldest,
            ];
        }
        usort($rows, fn ($x, $y) => [$y['total'], $x['driver']['full_name'] ?? ''] <=> [$x['total'], $y['driver']['full_name'] ?? '']);

        return $rows;
    }
}
