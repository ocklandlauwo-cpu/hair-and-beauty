<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approving and rejecting rent payments (Vehicle V3).
 *
 * Approval takes the next receipt number of the business (rent_receipt_counters, never reused) and
 * stores the agreement's arrears / credit just after this payment, so a reprinted receipt and the SMS
 * show what the driver was told. Callers send the payment SMS after their transaction commits.
 */
final class RentPayments
{
    public const NOT_PENDING_APPROVE = 'Only a pending payment can be approved.';

    public const NOT_PENDING_REJECT = 'Only a pending payment can be rejected.';

    public static function approve(int $paymentId, User $by): RentPayment
    {
        return DB::transaction(function () use ($paymentId, $by) {
            $agreementId = RentPayment::whereKey($paymentId)->value('rental_agreement_id');
            if ($agreementId === null) {
                abort(404);
            }
            // Agreement first (same order as recording), so approvals of one agreement queue up.
            $agreement = RentalAgreement::whereKey($agreementId)->lockForUpdate()->firstOrFail();
            $p = RentPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'pending' || $p->voided_at !== null) {
                throw ValidationException::withMessages(['payment' => self::NOT_PENDING_APPROVE]);
            }
            RentReconciliations::assertOpen($p->paid_on->toDateString(), 'payment');

            $p->update([
                'status' => 'approved', 'approved_by' => $by->id, 'approved_at' => now(),
                'receipt_no' => self::nextReceiptNo(),
            ]);

            $totals = RentLedger::for($agreement)['totals'];
            $p->update(['arrears_after' => $totals['arrears'], 'credit_after' => $totals['credit']]);

            return $p;
        });
    }

    public static function reject(int $paymentId, User $by, string $reason): RentPayment
    {
        return DB::transaction(function () use ($paymentId, $by, $reason) {
            $p = RentPayment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'pending' || $p->voided_at !== null) {
                throw ValidationException::withMessages(['payment' => self::NOT_PENDING_REJECT]);
            }
            RentReconciliations::assertOpen($p->paid_on->toDateString(), 'payment');
            $p->update(['status' => 'rejected', 'rejected_by' => $by->id, 'rejected_at' => now(), 'reject_reason' => $reason]);

            return $p;
        });
    }

    /** The next receipt number of the current business (RLS), e.g. RC-000042. Call inside a transaction. */
    public static function nextReceiptNo(): string
    {
        $no = (int) DB::selectOne('
            INSERT INTO rent_receipt_counters (last_no) VALUES (1)
            ON CONFLICT (business_id) DO UPDATE SET last_no = rent_receipt_counters.last_no + 1
            RETURNING last_no
        ')->last_no;

        return 'RC-'.str_pad((string) $no, 6, '0', STR_PAD_LEFT);
    }
}
