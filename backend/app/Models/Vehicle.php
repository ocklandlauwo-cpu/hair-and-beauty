<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Vehicle extends Model
{
    use BelongsToBusiness;

    /** `transferred` = sold to its driver under rent-to-own: never counted, assigned or changed again. */
    public const STATUSES = ['available', 'assigned', 'maintenance', 'accident', 'stolen', 'disposed', 'transferred'];

    /** Statuses that count against the plan's vehicle limit. */
    public const COUNTED = ['available', 'assigned', 'maintenance', 'accident'];

    protected $fillable = [
        'vehicle_type_id', 'plate_number', 'make', 'model', 'year', 'colour', 'chassis_number',
        'engine_number', 'purchase_date', 'purchase_cost', 'status', 'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return ['year' => 'integer', 'purchase_date' => 'date', 'purchase_cost' => 'decimal:2'];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(VehicleType::class, 'vehicle_type_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(VehicleAssignment::class);
    }

    public function openAssignment(): HasOne
    {
        return $this->hasOne(VehicleAssignment::class)->whereNull('ends_on');
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(VehicleStatusChange::class);
    }

    public function rentalAgreements(): HasMany
    {
        return $this->hasMany(RentalAgreement::class);
    }
}
