<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An accident, theft, breakdown, repossession or other event on a vehicle (Vehicle V5). Resolved, never deleted. */
class VehicleIncident extends Model
{
    use BelongsToBusiness;

    public const TYPES = ['accident', 'theft', 'breakdown', 'repossession', 'other'];

    public const INSURANCE_STATUSES = ['none', 'claimed', 'paid', 'rejected'];

    /** Incident type => the vehicle status "also set the vehicle status" applies. */
    public const VEHICLE_STATUS = ['accident' => 'accident', 'theft' => 'stolen', 'breakdown' => 'maintenance'];

    protected $fillable = [
        'vehicle_id', 'driver_id', 'type', 'occurred_on', 'location', 'description', 'police_reference',
        'authorization_reference', 'estimated_loss', 'insurance_claim_reference', 'insurance_status',
        'insurance_amount', 'status', 'resolution', 'resolved_on', 'resolved_by', 'reported_by', 'reported_by_driver_id',
    ];

    protected function casts(): array
    {
        return [
            'occurred_on' => 'date', 'resolved_on' => 'date',
            'estimated_loss' => 'decimal:2', 'insurance_amount' => 'decimal:2',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function reportedByDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'reported_by_driver_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
