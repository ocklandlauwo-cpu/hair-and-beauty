<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Driver extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['active', 'inactive', 'blacklisted'];

    protected $fillable = [
        'full_name', 'phone', 'national_id', 'licence_number', 'licence_class', 'licence_expiry',
        'date_of_birth', 'address', 'emergency_contact_name', 'emergency_contact_phone', 'status', 'notes',
    ];

    /** V7: the portal PIN hash never leaves the server. Portal columns are set with forceFill only. */
    protected $hidden = ['portal_pin_hash'];

    protected function casts(): array
    {
        return [
            'licence_expiry' => 'date', 'date_of_birth' => 'date',
            'portal_pin_set_at' => 'datetime', 'portal_locked_until' => 'datetime', 'portal_last_login_at' => 'datetime',
        ];
    }

    public function portalEnabled(): bool
    {
        return $this->portal_pin_hash !== null && $this->status === 'active';
    }

    public function guarantors(): HasMany
    {
        return $this->hasMany(Guarantor::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(VehicleAssignment::class);
    }

    public function openAssignment(): HasOne
    {
        return $this->hasOne(VehicleAssignment::class)->whereNull('ends_on');
    }

    public function rentalAgreements(): HasMany
    {
        return $this->hasMany(RentalAgreement::class);
    }
}
