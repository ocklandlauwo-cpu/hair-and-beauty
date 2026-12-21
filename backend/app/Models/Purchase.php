<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Purchase extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['purchased_by', 'supplier_id', 'supplier_name', 'invoice_number', 'purchase_date', 'notes'];

    protected function casts(): array
    {
        return ['purchase_date' => 'date', 'deleted_at' => 'datetime'];
    }

    /**
     * Purchases not deleted by a correction. Deliberately a scope rather than SoftDeletes,
     * so every query states whether it includes deleted purchases.
     */
    public function scopeNotDeleted(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('deleted_at'));
    }

    public function purchasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'purchased_by');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(PurchaseAdjustment::class);
    }
}
