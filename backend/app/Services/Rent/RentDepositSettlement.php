<?php

namespace App\Services\Rent;

use App\Models\RentalAgreement;
use App\Models\User;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SRS decision 8: settle the security deposit once the agreement has ended (or ownership was
 * transferred): refund it in full, refund part (the rest deducted, with a reason), or forfeit it
 * (nothing refunded, with a reason). Recorded once.
 */
class RentDepositSettlement
{
    public static function settle(RentalAgreement $a, float $refunded, ?string $reason, string $settledOn, User $by): RentalAgreement
    {
        return DB::transaction(function () use ($a, $refunded, $reason, $settledOn, $by) {
            $locked = RentalAgreement::anyStatus()->whereKey($a->id)->lockForUpdate()->firstOrFail();
            $deposit = round((float) $locked->deposit_amount, 2);
            $error = match (true) {
                $locked->deposit_settled_on !== null => ['deposit', 'The deposit was already settled.'],
                $locked->status === 'cancelled' => ['deposit', 'A cancelled agreement has no deposit to settle.'],
                $deposit <= 0 => ['deposit', 'This agreement has no deposit to settle.'],
                $locked->status === 'active' => ['deposit', 'Settle the deposit after the agreement has ended.'],
                $refunded > $deposit => ['refunded', 'The refund cannot be more than the deposit ('.number_format($deposit, 0).').'],
                $settledOn > Carbon::now(VehicleStatusService::TIMEZONE)->toDateString() => ['settled_on', 'The settlement date cannot be in the future.'],
                $locked->ends_on !== null && $settledOn < $locked->ends_on->toDateString() => ['settled_on', 'The settlement date cannot be before the agreement ended ('.$locked->ends_on->toDateString().').'],
                default => null,
            };
            if ($error !== null) {
                throw ValidationException::withMessages([$error[0] => $error[1]]);
            }
            $reason = trim((string) $reason);
            if ($refunded < $deposit && $reason === '') {
                throw ValidationException::withMessages(['reason' => 'Say why part or all of the deposit is kept.']);
            }

            $locked->forceFill([
                'deposit_refunded' => $refunded,
                'deposit_deducted' => round($deposit - $refunded, 2),
                'deposit_settlement_reason' => $reason === '' ? null : $reason,
                'deposit_settled_on' => $settledOn,
                'deposit_settled_by' => $by->id,
                'deposit_settled_at' => now(),
            ])->save();

            return $locked->fresh();
        });
    }

    /** The settlement for the agreement page, or null when not settled. */
    public static function present(RentalAgreement $a): ?array
    {
        if ($a->deposit_settled_on === null) {
            return null;
        }
        $refunded = (float) $a->deposit_refunded;
        $deducted = (float) $a->deposit_deducted;

        return [
            'outcome' => $deducted <= 0 ? 'refunded' : ($refunded <= 0 ? 'forfeited' : 'deducted'),
            'refunded' => $refunded,
            'deducted' => $deducted,
            'reason' => $a->deposit_settlement_reason,
            'settled_on' => $a->deposit_settled_on->toDateString(),
            'by' => $a->deposit_settled_by ? User::whereKey($a->deposit_settled_by)->value('name') : null,
        ];
    }
}
