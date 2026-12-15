<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A rent payment by a driver against an agreement: pending until approved (only approved, not voided
 * payments count). Rejected and voided payments stay for the record.
 */
class RentPayment extends Model
{
    use BelongsToBusiness;

    protected $fillable = [
        'rental_agreement_id', 'driver_id', 'amount', 'paid_on', 'payment_method', 'reference', 'notes',
        'recorded_by', 'voided_at', 'voided_by', 'void_reason',
        'status', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'reject_reason',
        'receipt_no', 'arrears_after', 'credit_after',
    ];

    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2', 'paid_on' => 'date', 'voided_at' => 'datetime',
            'approved_at' => 'datetime', 'rejected_at' => 'datetime',
            'arrears_after' => 'decimal:2', 'credit_after' => 'decimal:2',
        ];
    }

    /** Payments that reduce what the driver owes: approved and not voided. */
    public function scopeCounted(Builder $q): Builder
    {
        return $q->where('status', 'approved')->whereNull('voided_at');
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(RentalAgreement::class, 'rental_agreement_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function smsMessages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }

    /** The newest payment SMS (what the screens show). */
    public function latestSms(): HasOne
    {
        return $this->hasOne(SmsMessage::class)->latestOfMany();
    }
}
