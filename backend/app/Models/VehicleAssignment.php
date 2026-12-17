<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** A driver holding a vehicle from starts_on until ends_on (null while still open). */
class VehicleAssignment extends Model
{
    use BelongsToBusiness;

    protected $fillable = [
        'vehicle_id', 'driver_id', 'starts_on', 'ends_on', 'end_reason', 'assigned_by', 'ended_by',
        'start_mileage', 'start_condition', 'end_mileage', 'end_condition',
    ];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'start_mileage' => 'integer', 'end_mileage' => 'integer'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function rentalAgreement(): HasOne
    {
        return $this->hasOne(RentalAgreement::class);
    }
}
