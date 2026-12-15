<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money spent on a vehicle, or on the vehicle business when vehicle_id is null (Vehicle V5). Voided, never deleted. */
class VehicleExpense extends Model
{
    use BelongsToBusiness;

    public const CATEGORIES = ['maintenance', 'repair', 'insurance', 'fuel', 'permit', 'personnel', 'accident_recovery', 'transfer', 'other'];

    public const BORNE_BY = ['business', 'driver'];

    protected $fillable = [
        'vehicle_id', 'category', 'amount', 'spent_on', 'borne_by', 'driver_id', 'payment_method', 'reference',
        'description', 'recorded_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'spent_on' => 'date', 'voided_at' => 'datetime'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
