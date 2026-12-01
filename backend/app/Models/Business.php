<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Business extends Model
{
    public const MODULES = ['customers', 'saloon_center', 'attendance', 'distribution', 'expiry_tracking', 'wholesale_tier'];

    protected $fillable = [
        'name', 'slug', 'industry', 'contact_phone', 'contact_email', 'is_active',
        'owner_name', 'address', 'tin', 'plan_id', 'trial_ends_at', 'modules', 'settings',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'trial_ends_at' => 'date',
            'modules' => 'array',
            'settings' => 'array',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscriptionEntries(): HasMany
    {
        return $this->hasMany(SubscriptionEntry::class);
    }
}
