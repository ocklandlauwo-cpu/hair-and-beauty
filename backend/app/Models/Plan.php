<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A platform price-sheet plan (platform table, not tenant-scoped). */
class Plan extends Model
{
    /** The plan-gated feature keys (enforced in Project 3). */
    public const FEATURES = [
        'bank_cash', 'purchase_forecast', 'branch_transfers', 'attendance',
        'consolidated_dashboard', 'branch_comparison', 'excel_pdf_reports', 'priority_support',
        'ai_reports', 'asked_products',
    ];

    public const TYPES = ['retail', 'vehicle', 'stationery'];

    protected $fillable = [
        'code', 'name', 'monthly_price', 'annual_price', 'max_shops', 'max_users',
        'max_products', 'sms_per_month', 'features', 'is_active', 'business_type', 'max_vehicles',
    ];

    protected function casts(): array
    {
        return [
            'monthly_price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'max_shops' => 'integer',
            'max_users' => 'integer',
            'max_products' => 'integer',
            'max_vehicles' => 'integer',
            'sms_per_month' => 'integer',
            'features' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function businesses(): HasMany
    {
        return $this->hasMany(Business::class);
    }
}
