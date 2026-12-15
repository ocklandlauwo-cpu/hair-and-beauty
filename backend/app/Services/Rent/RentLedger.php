<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\RentalTerm;
use App\Models\RentPayment;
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
        $paused = PausedDays::forVehicles($agreements->pluck('vehicle_id')->unique()->values()->all(), $from, $today);

        $result = [];
        foreach ($agreements as $a) {
            $schedule = RentSchedule::build(
                ($terms[$a->id] ?? collect())->map(fn (RentalTerm $t) => [
                    'id' => $t->id,
                    'effective_from' => $t->effective_from->toDateString(),
                    'frequency' => $t->frequency,
                    'amount_cents' => self::cents($t->amount),
                    'due_weekday' => $t->due_weekday,
                    'grace_days' => $t->grace_days,
                ])->values()->all(),
                $a->starts_on->toDateString(),
                $a->ends_on?->toDateString(),
                $paused[$a->vehicle_id] ?? [],
                self::cents($paid[$a->id] ?? '0'),
                $today,
            );
            $result[$a->id] = self::toShillings($schedule);
        }

        return $result;
    }

    private static function toShillings(array $schedule): array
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
        ]];
    }

    /** "70000.00" (numeric(18,2) as text) to integer cents without float error. */
    private static function cents(string|int|float $amount): int
    {
        $s = is_string($amount) ? $amount : number_format((float) $amount, 2, '.', '');
        [$whole, $fraction] = array_pad(explode('.', $s, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }
}
