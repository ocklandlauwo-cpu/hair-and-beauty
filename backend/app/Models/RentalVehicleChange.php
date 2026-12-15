<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A driver moved to another vehicle under the same rent agreement (Vehicle V4); changed_on is the new vehicle's first day. */
class RentalVehicleChange extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $fillable = [
        'rental_agreement_id', 'from_assignment_id', 'to_assignment_id', 'from_vehicle_id', 'to_vehicle_id',
        'changed_on', 'reason', 'changed_by',
    ];

    protected function casts(): array
    {
        return ['changed_on' => 'date'];
    }

    public function fromVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'from_vehicle_id');
    }

    public function toVehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'to_vehicle_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
