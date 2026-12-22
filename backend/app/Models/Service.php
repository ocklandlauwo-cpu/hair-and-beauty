<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A stationery service (printing, binding...) at one fixed price per charged unit. */
class Service extends Model
{
    use BelongsToBusiness;

    public const ACTIVITIES = [
        'printing' => 'Printing', 'photocopy' => 'Photocopy', 'scanning' => 'Scanning', 'binding' => 'Binding',
        'lamination' => 'Lamination', 'passport' => 'Passport photos', 'typing' => 'Typing', 'internet' => 'Internet',
        'online_applications' => 'Online applications', 'design' => 'Design', 'stamps' => 'Stamps', 'other' => 'Other',
    ];

    public const CHARGE_UNITS = ['page', 'document', 'piece', 'set', 'minute', 'hour', 'application'];

    /** Business settings key: the activity codes switched off (their services are not sold). */
    public const ACTIVITIES_OFF_SETTING = 'service_activities_off';

    protected $fillable = ['name', 'activity', 'charge_unit', 'price', 'is_active', 'asset_id', 'counter', 'clicks_per_unit'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    /** Bulk prices (P2-5). */
    public function tiers(): HasMany
    {
        return $this->hasMany(ServicePriceTier::class);
    }

    public function materials(): HasMany
    {
        return $this->hasMany(ServiceMaterial::class);
    }

    /** @return list<string> */
    public static function activitiesOff(Business $business): array
    {
        return array_values(array_intersect(array_keys(self::ACTIVITIES), (array) ($business->settings[self::ACTIVITIES_OFF_SETTING] ?? [])));
    }
}
