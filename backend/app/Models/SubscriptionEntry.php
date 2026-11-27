<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A subscription payment, add-on or extension of a business (platform table, not
 * tenant-scoped). Never edited or deleted; mistakes are voided and re-entered.
 */
class SubscriptionEntry extends Model
{
    /** Mirrors the subscription_entries CHECK constraints. */
    public const BILLING_CYCLES = ['monthly', 'annual'];

    public const PAYMENT_METHODS = ['cash', 'bank', 'mpesa', 'tigo_pesa', 'airtel_money', 'halopesa', 'other'];

    protected $fillable = [
        'business_id', 'type', 'plan_id', 'billing_cycle', 'addon_type', 'addon_quantity',
        'period_start', 'period_end', 'amount', 'payment_method', 'payment_reference', 'paid_at',
        'note', 'created_by', 'voided_at', 'voided_by', 'void_reason',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'paid_at' => 'date',
            'amount' => 'decimal:2',
            'addon_quantity' => 'integer',
            'voided_at' => 'datetime',
        ];
    }

    public function scopeNotVoided(Builder $query): Builder
    {
        return $query->whereNull('voided_at');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
