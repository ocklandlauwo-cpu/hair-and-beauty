<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Business extends Model
{
    public const MODULES = ['customers', 'saloon_center', 'attendance', 'distribution', 'expiry_tracking', 'wholesale_tier', 'measured_products'];

    public const TYPES = ['retail', 'vehicle', 'stationery'];

    /** Types run on the retail engine (products, stock, purchases, sales, shops). */
    public const RETAIL_FAMILY = ['retail', 'stationery'];

    /** New products' wholesale threshold when the business has not set its own (Project 4). */
    public const DEFAULT_WHOLESALE_THRESHOLD = 12;

    protected $fillable = [
        'name', 'slug', 'industry', 'contact_phone', 'contact_email', 'is_active',
        'owner_name', 'address', 'tin', 'plan_id', 'business_type', 'trial_ends_at', 'modules', 'settings',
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

    /** A stationery business with one shop that buys straight into it: no store, no second shop. */
    public function isSingleShop(): bool
    {
        return ! empty($this->settings['single_shop']);
    }

    /** Retail and stationery share the retail engine. */
    public function isRetailFamily(): bool
    {
        return in_array($this->business_type ?? 'retail', self::RETAIL_FAMILY, true);
    }

    public function isVehicle(): bool
    {
        return $this->business_type === 'vehicle';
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

    /** The name shown on the branded login, the app header and reports: settings.display_name, else the legal name. */
    public function displayName(): string
    {
        $display = trim((string) ($this->settings['display_name'] ?? ''));

        return $display !== '' ? $display : $this->name;
    }

    public function defaultWholesaleThreshold(): int
    {
        $value = $this->settings['default_wholesale_threshold'] ?? null;

        return is_int($value) && $value >= 1 ? $value : self::DEFAULT_WHOLESALE_THRESHOLD;
    }

    /** Path of the logo on the public disk (settings.logo_path), or null. */
    public function logoPath(): ?string
    {
        $path = $this->settings['logo_path'] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    /** Absolute URL of the logo (public disk, APP_URL based), or null. */
    public function logoUrl(): ?string
    {
        $path = $this->logoPath();

        return $path === null ? null : Storage::disk('public')->url($path);
    }
}
