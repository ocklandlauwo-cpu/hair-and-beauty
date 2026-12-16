<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A dated pause of rent on one agreement (Vehicle V4). Only approved suspensions pause rent. */
class RentSuspension extends Model
{
    use BelongsToBusiness;

    public const REASONS = ['illness', 'accident', 'breakdown', 'other'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    public const MAX_DAYS = 90;

    protected $fillable = [
        'rental_agreement_id', 'reason', 'starts_on', 'ends_on', 'notes', 'status', 'requested_by', 'requested_by_driver_id',
        'decided_by', 'decided_at', 'decision_note', 'cancelled_by', 'cancelled_at', 'cancel_reason',
    ];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'decided_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    /** Suspensions that pause rent. */
    public function scopeInEffect(Builder $q): Builder
    {
        return $q->where('status', 'approved');
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(RentalAgreement::class, 'rental_agreement_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function requestedByDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'requested_by_driver_id');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
