<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\RentSuspension;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rent suspensions (Vehicle V4): a dated pause of one agreement's rent for a driver's reason. A request
 * by a suspensions.approve holder is approved at once; others wait as pending. Approved days pay no
 * rent (RentLedger); earlier arrears stay. Every check runs with the agreement row locked, so two
 * requests for one agreement cannot both pass the overlap check.
 */
final class RentSuspensions
{
    public const NOT_PENDING_APPROVE = 'Only a pending suspension can be approved.';

    public const NOT_PENDING_REJECT = 'Only a pending suspension can be rejected.';

    public const NOT_APPROVED_CANCEL = 'Only an approved suspension can be cancelled.';

    public const ENDED = 'This agreement has ended.';

    /**
     * @param  array{reason: string, starts_on: string, ends_on: string, notes?: ?string}  $v
     * @param  ?int  $driverId  V7: sent by this driver from the portal ($by is then null): always pending
     */
    public static function create(int $agreementId, array $v, ?User $by, ?int $driverId = null): RentSuspension
    {
        return DB::transaction(function () use ($agreementId, $v, $by, $driverId) {
            $a = RentalAgreement::whereKey($agreementId)->lockForUpdate()->firstOrFail();
            if ($a->status !== 'active') {
                throw ValidationException::withMessages(['agreement' => self::ENDED]);
            }
            if ($v['starts_on'] < $a->starts_on->toDateString()) {
                throw ValidationException::withMessages(['starts_on' => 'The suspension cannot start before the rent agreement ('.$a->starts_on->toDateString().').']);
            }
            self::assertNoOverlap($a->id, $v['starts_on'], $v['ends_on']);

            $approve = $by !== null && $by->hasPermission('suspensions.approve');

            return RentSuspension::create([
                'rental_agreement_id' => $a->id, 'reason' => $v['reason'],
                'starts_on' => $v['starts_on'], 'ends_on' => $v['ends_on'], 'notes' => $v['notes'] ?? null,
                'status' => $approve ? 'approved' : 'pending', 'requested_by' => $by?->id, 'requested_by_driver_id' => $driverId,
                'decided_by' => $approve ? $by->id : null, 'decided_at' => $approve ? now() : null,
            ]);
        });
    }

    public static function approve(int $id, User $by): RentSuspension
    {
        return self::decide($id, function (RentSuspension $s, RentalAgreement $a) use ($by) {
            if ($s->status !== 'pending') {
                throw ValidationException::withMessages(['suspension' => self::NOT_PENDING_APPROVE]);
            }
            if ($a->ends_on !== null && $s->ends_on->toDateString() > $a->ends_on->toDateString()) {
                throw ValidationException::withMessages(['suspension' => 'The agreement ended on '.$a->ends_on->toDateString().', before this suspension ends.']);
            }
            self::assertNoOverlap($a->id, $s->starts_on->toDateString(), $s->ends_on->toDateString(), $s->id);
            $s->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now()]);
        });
    }

    public static function reject(int $id, User $by, string $note): RentSuspension
    {
        return self::decide($id, function (RentSuspension $s) use ($by, $note) {
            if ($s->status !== 'pending') {
                throw ValidationException::withMessages(['suspension' => self::NOT_PENDING_REJECT]);
            }
            $s->update(['status' => 'rejected', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
        });
    }

    public static function cancel(int $id, User $by, string $reason): RentSuspension
    {
        return self::decide($id, function (RentSuspension $s) use ($by, $reason) {
            if ($s->status !== 'approved') {
                throw ValidationException::withMessages(['suspension' => self::NOT_APPROVED_CANCEL]);
            }
            $s->update(['status' => 'cancelled', 'cancelled_by' => $by->id, 'cancelled_at' => now(), 'cancel_reason' => $reason]);
        });
    }

    /** Locks the agreement, then the suspension, and applies $change. */
    private static function decide(int $id, callable $change): RentSuspension
    {
        return DB::transaction(function () use ($id, $change) {
            $agreementId = RentSuspension::whereKey($id)->value('rental_agreement_id');
            if ($agreementId === null) {
                abort(404);
            }
            $a = RentalAgreement::whereKey($agreementId)->lockForUpdate()->firstOrFail();
            $s = RentSuspension::whereKey($id)->lockForUpdate()->firstOrFail();
            $change($s, $a);

            return $s;
        });
    }

    private static function assertNoOverlap(int $agreementId, string $from, string $to, ?int $ignoreId = null): void
    {
        $other = RentSuspension::where('rental_agreement_id', $agreementId)
            ->whereIn('status', ['pending', 'approved'])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where('starts_on', '<=', $to)->where('ends_on', '>=', $from)
            ->orderBy('starts_on')->first();
        if ($other) {
            throw ValidationException::withMessages(['starts_on' => 'This overlaps another suspension ('
                .$other->starts_on->toDateString().' – '.$other->ends_on->toDateString().').']);
        }
    }
}
