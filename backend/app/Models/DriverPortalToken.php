<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A signed-in driver's portal session (Vehicle V7). Platform table (no RLS): it is looked up by
 * token hash before any business context exists. Only the sha256 of the bearer token is stored.
 */
class DriverPortalToken extends Model
{
    public const UPDATED_AT = null;

    public const LIFETIME_DAYS = 30;

    protected $fillable = ['business_id', 'driver_id', 'token_hash', 'expires_at', 'last_used_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
