<?php

namespace App\Services\Rent;

use App\Models\Business;
use App\Models\PaymentMethod;
use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Models\RentReconciliation;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Collection reconciliation (Vehicle V4, SRS FR-10): for a date range, rent that fell due (ledger
 * periods with due_on in range) against approved collections per payment method (paid_on in range).
 * Closing snapshots the figures and the amounts the owner counted; while closed, payments dated in the
 * range cannot be recorded, approved, rejected or voided (assertOpen) until it is reopened.
 *
 * Closing takes the business row FOR NO KEY UPDATE; assertOpen takes it FOR SHARE, so a payment change
 * and a close of the same business never interleave.
 */
final class RentReconciliations
{
    public const MAX_DAYS = 366;

    /** @return array{from: string, to: string, expected: float, collected: float, by_method: list<array>, pending: array, voided: array, difference: float} */
    public static function figures(string $from, string $to): array
    {
        $agreements = RentalAgreement::with('terms')->where('starts_on', '<=', $to)->get();
        $expected = 0.0;
        foreach (RentLedger::forMany($agreements) as $ledger) {
            foreach ($ledger['periods'] as $p) {
                if ($p['due_on'] >= $from && $p['due_on'] <= $to) {
                    $expected += $p['due'];
                }
            }
        }

        $inRange = fn () => RentPayment::whereBetween('paid_on', [$from, $to]);
        $names = PaymentMethod::pluck('name', 'code');
        $byMethod = $inRange()->counted()
            ->groupBy('payment_method')->orderBy('payment_method')
            ->selectRaw('payment_method, COUNT(*) AS n, SUM(amount) AS total')->get()
            ->map(fn ($r) => [
                'method' => $r->payment_method,
                'name' => $names[$r->payment_method] ?? $r->payment_method,
                'count' => (int) $r->n,
                'amount' => (float) $r->total,
            ])->values()->all();
        $collected = array_sum(array_column($byMethod, 'amount'));
        $pending = $inRange()->where('status', 'pending')->whereNull('voided_at')->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total')->first();
        $voided = $inRange()->whereNotNull('voided_at')->selectRaw('COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total')->first();

        return [
            'from' => $from, 'to' => $to,
            'expected' => round($expected, 2),
            'collected' => round($collected, 2),
            'by_method' => $byMethod,
            'pending' => ['count' => (int) $pending->n, 'amount' => (float) $pending->total],
            'voided' => ['count' => (int) $voided->n, 'amount' => (float) $voided->total],
            'difference' => round($collected - $expected, 2),
        ];
    }

    /** @param  array<string, float|int|null>  $counted  payment method code => amount counted */
    public static function close(string $from, string $to, array $counted, ?string $notes, User $by): RentReconciliation
    {
        return DB::transaction(function () use ($from, $to, $counted, $notes, $by) {
            Business::whereKey(BusinessContext::id())->lock('FOR NO KEY UPDATE')->firstOrFail();

            $overlap = self::closedOverlapping($from, $to)->first();
            if ($overlap) {
                throw ValidationException::withMessages(['from' => 'This period overlaps a closed reconciliation ('
                    .$overlap->from_date->toDateString().' – '.$overlap->to_date->toDateString().').']);
            }

            $f = self::figures($from, $to);
            $clean = [];
            foreach ($counted as $code => $amount) {
                $clean[(string) $code] = $amount === null || $amount === '' ? null : round((float) $amount, 2);
            }

            return RentReconciliation::create([
                'from_date' => $from, 'to_date' => $to,
                'expected' => $f['expected'], 'collected' => $f['collected'], 'by_method' => $f['by_method'],
                'counted' => (object) $clean, 'pending_amount' => $f['pending']['amount'], 'notes' => $notes,
                'closed_by' => $by->id, 'closed_at' => now(),
            ]);
        });
    }

    public static function reopen(int $id, User $by, string $reason): RentReconciliation
    {
        return DB::transaction(function () use ($id, $by, $reason) {
            Business::whereKey(BusinessContext::id())->lock('FOR NO KEY UPDATE')->firstOrFail();
            $r = RentReconciliation::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($r->reopened_at !== null) {
                throw ValidationException::withMessages(['reconciliation' => 'This reconciliation is already open.']);
            }
            $r->update(['reopened_by' => $by->id, 'reopened_at' => now(), 'reopen_reason' => $reason]);

            return $r;
        });
    }

    /**
     * Refuses a change to a payment dated in a closed period (422 on $field). Locks the business row
     * FOR SHARE until the caller's transaction ends, so a close cannot slip in between.
     */
    public static function assertOpen(string $date, string $field = 'paid_on'): void
    {
        Business::whereKey(BusinessContext::id())->lock('FOR SHARE')->first();
        $closed = self::closedOverlapping($date, $date)->first();
        if ($closed) {
            throw ValidationException::withMessages([$field => "{$date} is in a closed reconciliation ("
                .$closed->from_date->toDateString().' – '.$closed->to_date->toDateString().'). Reopen it first.']);
        }
    }

    public static function closedOverlapping(string $from, string $to)
    {
        return RentReconciliation::closed()->where('from_date', '<=', $to)->where('to_date', '>=', $from)->orderBy('from_date');
    }
}
