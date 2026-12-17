<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\RentalTerm;
use App\Models\RentPayment;
use App\Models\RentSuspension;
use App\Models\VehicleAssignment;
use App\Services\Fleet\VehicleStatusService;
use App\Support\PhoneNumber;
use App\Support\PlateNumber;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Agreements with their computed figures (dues, arrears, credit) for the Rent list and the fleet summary.
 * Not paginated: rows sort by computed arrears, so every row is needed (fleets are small).
 */
class RentOverview
{
    private static function today(): string
    {
        return Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
    }

    /**
     * @param  array{status?: ?string, behind?: bool, search?: ?string, driver_id?: ?int, vehicle_id?: ?int}  $filters
     * @return array{data: list<array>, totals: array, without_agreement: list<array>}
     */
    public function list(array $filters): array
    {
        $today = self::today();
        $search = trim((string) ($filters['search'] ?? ''));
        $status = $filters['status'] ?? 'all';

        // Cancelled agreements show only when asked for (they count nowhere else).
        $agreements = ($status === 'cancelled' ? RentalAgreement::anyStatus()->where('status', 'cancelled') : RentalAgreement::query())
            ->with(['driver:id,full_name,phone', 'vehicle:id,plate_number', 'terms'])
            ->when(in_array($status, ['active', 'ended', 'completed'], true), fn ($q) => $q->where('status', $status))
            ->when($filters['driver_id'] ?? null, fn ($q, $v) => $q->where('driver_id', (int) $v))
            ->when($filters['vehicle_id'] ?? null, fn ($q, $v) => $q->where('vehicle_id', (int) $v))
            ->when($search !== '', fn ($q) => $this->search($q, $search))
            ->get();

        $ledgers = RentLedger::forMany($agreements, $today);
        $pending = self::pending($agreements->pluck('id')->all());
        $rows = $agreements->map(fn (RentalAgreement $a) => self::row($a, $ledgers[$a->id], $today, $pending[$a->id] ?? null));
        if ($filters['behind'] ?? false) {
            $rows = $rows->filter(fn (array $r) => $r['arrears'] > 0);
        }
        $rows = $rows->sort(fn (array $x, array $y) => [$y['arrears'], $y['days_overdue'], mb_strtolower($x['driver']['full_name'] ?? '')]
            <=> [$x['arrears'], $x['days_overdue'], mb_strtolower($y['driver']['full_name'] ?? '')])->values()->all();

        $totals = self::totals($rows) + ['pending_suspensions' => RentSuspension::where('status', 'pending')->count()];

        return ['data' => $rows, 'totals' => $totals, 'without_agreement' => $this->withoutAgreement($search)];
    }

    /** Fleet-wide totals for the vehicle summary card. */
    public function summary(): array
    {
        $agreements = RentalAgreement::with('terms')->get();
        $today = self::today();
        $ledgers = RentLedger::forMany($agreements, $today);
        $t = self::totals($agreements->map(fn (RentalAgreement $a) => [
            'status' => $a->status, 'driver' => ['id' => $a->driver_id],
            'arrears' => $ledgers[$a->id]['totals']['arrears'], 'ahead' => $ledgers[$a->id]['totals']['credit'],
        ])->all());

        return ['total_arrears' => $t['arrears'], 'arrears_from_ended' => $t['arrears_from_ended'], 'drivers_behind' => $t['drivers_behind']];
    }

    /** The term in force today (the first one if none has started). */
    public static function currentTerm(RentalAgreement $a, string $today): ?RentalTerm
    {
        return $a->terms->filter(fn (RentalTerm $t) => $t->effective_from->toDateString() <= $today)->last() ?? $a->terms->first();
    }

    /**
     * Pending (waiting for approval, not voided) payments per agreement.
     *
     * @param  list<int>  $ids
     * @return array<int, array{amount: float, count: int}>
     */
    public static function pending(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return RentPayment::whereIn('rental_agreement_id', $ids)->where('status', 'pending')->whereNull('voided_at')
            ->groupBy('rental_agreement_id')
            ->selectRaw('rental_agreement_id, SUM(amount) AS amount, COUNT(*) AS n')
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->rental_agreement_id => ['amount' => (float) $r->amount, 'count' => (int) $r->n]])
            ->all();
    }

    /** @param  ?array{amount: float, count: int}  $pending */
    public static function row(RentalAgreement $a, array $ledger, string $today, ?array $pending = null): array
    {
        $term = self::currentTerm($a, $today);
        $t = $ledger['totals'];

        return [
            'id' => $a->id,
            'status' => $a->status,
            'starts_on' => $a->starts_on->toDateString(),
            'ends_on' => $a->ends_on?->toDateString(),
            'driver' => $a->driver ? ['id' => $a->driver->id, 'full_name' => $a->driver->full_name, 'phone' => $a->driver->phone] : null,
            'vehicle' => $a->vehicle ? ['id' => $a->vehicle->id, 'plate_number' => $a->vehicle->plate_number] : null,
            'current_term' => $term ? [
                'amount' => (float) $term->amount, 'frequency' => $term->frequency,
                'due_weekday' => $term->due_weekday, 'due_day' => $term->due_day, 'grace_days' => $term->grace_days,
            ] : null,
            'due_to_date' => $t['due_to_date'],
            'paid' => $t['paid'],
            'arrears' => $t['arrears'],
            'ahead' => $t['credit'],
            'days_overdue' => $t['days_overdue'],
            'pending' => $pending['amount'] ?? 0.0,
            'pending_count' => $pending['count'] ?? 0,
            'kind' => $a->kind,
            // Rent-to-own only (null for rent): from the ledger, capped at the contract total.
            'contract' => $a->kind === 'rent_to_own' ? [
                'total' => $t['contract_total'], 'purchase_deposit' => $t['purchase_deposit'],
                'cash_value' => $a->cash_value === null ? null : (float) $a->cash_value,
                'remaining' => $t['remaining'], 'overpaid' => $t['overpaid'], 'paid_off' => $t['paid_off'],
                'expected_payoff_on' => $t['expected_payoff_on'],
            ] : null,
        ];
    }

    /** @param  list<array>  $rows */
    public static function totals(array $rows): array
    {
        $behind = [];
        $arrears = $ahead = $fromEnded = $pending = 0.0;
        $pendingCount = 0;
        foreach ($rows as $r) {
            $pending += $r['pending'] ?? 0.0;
            $pendingCount += $r['pending_count'] ?? 0;
            $arrears += $r['arrears'];
            $ahead += $r['ahead'];
            if ($r['status'] === 'ended') {
                $fromEnded += $r['arrears'];
            }
            if ($r['arrears'] > 0 && isset($r['driver']['id'])) {
                $behind[$r['driver']['id']] = true;
            }
        }

        return [
            'arrears' => $arrears, 'ahead' => $ahead, 'arrears_from_ended' => $fromEnded, 'drivers_behind' => count($behind),
            'pending_amount' => $pending, 'pending_count' => $pendingCount,
        ];
    }

    /** Open assignments still without a rent agreement (only the search filter applies). */
    private function withoutAgreement(string $search): array
    {
        return VehicleAssignment::with(['vehicle:id,plate_number', 'driver:id,full_name'])
            ->whereNull('ends_on')->whereDoesntHave('rentalAgreement')
            ->when($search !== '', fn ($q) => $this->search($q, $search))
            ->orderBy('starts_on')->orderBy('id')
            ->get()
            ->map(fn (VehicleAssignment $a) => [
                'assignment_id' => $a->id,
                'vehicle' => $a->vehicle ? ['id' => $a->vehicle->id, 'plate_number' => $a->vehicle->plate_number] : null,
                'driver' => $a->driver ? ['id' => $a->driver->id, 'full_name' => $a->driver->full_name] : null,
                'starts_on' => $a->starts_on->toDateString(),
            ])->all();
    }

    /** Driver name or phone, or plate (normalised like the V1 lists). Phones need 4+ digits so "MC 1" is not a phone search. */
    private function search(Builder $q, string $search): Builder
    {
        $esc = fn (string $s) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
        $name = '%'.$esc(mb_strtolower($search)).'%';
        $plate = '%'.$esc(PlateNumber::normalize($search)).'%';
        $digits = preg_replace('/\D+/', '', $search);

        return $q->where(function ($w) use ($name, $plate, $digits, $search) {
            $w->whereHas('driver', function ($d) use ($name, $digits, $search) {
                $d->whereRaw('lower(full_name) like ?', [$name]);
                if (strlen($digits) >= 4) {
                    $d->orWhere('phone', 'like', '%'.$digits.'%')->orWhere('phone', 'like', '%'.PhoneNumber::normalize($search).'%');
                }
            })->orWhereHas('vehicle', fn ($v) => $v->where('plate_number', 'like', $plate));
        });
    }
}
