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
    public const TYPES = ['subscription', 'addon', 'extension'];

    public const ADDON_TYPES = ['branch', 'user', 'sms'];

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

    /** The platform API shape of an entry. */
    public function toPlatformArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'plan_id' => $this->plan_id,
            'billing_cycle' => $this->billing_cycle,
            'addon_type' => $this->addon_type,
            'addon_quantity' => $this->addon_quantity,
            'period_start' => $this->period_start?->toDateString(),
            'period_end' => $this->period_end?->toDateString(),
            'amount' => $this->amount,
            'payment_method' => $this->payment_method,
            'payment_reference' => $this->payment_reference,
            'paid_at' => $this->paid_at?->toDateString(),
            'note' => $this->note,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'voided_at' => $this->voided_at?->toIso8601String(),
            'voided_by' => $this->voided_by,
            'void_reason' => $this->void_reason,
        ];
    }
}
