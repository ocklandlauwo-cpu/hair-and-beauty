<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Product extends Model
{
    use BelongsToBusiness;

    public const MEASURES = ['piece', 'kg', 'litre', 'metre'];

    protected $fillable = [
        'category_id', 'name', 'sku', 'unit', 'measure',
        'wholesale_threshold', 'wholesale_price', 'retail_price',
        'latest_cost', 'image_path', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'wholesale_threshold' => 'decimal:3',
            'wholesale_price' => 'decimal:2',
            'retail_price' => 'decimal:2',
            'latest_cost' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class);
    }

    public function isMeasured(): bool
    {
        return $this->measure !== 'piece';
    }

    /** True when any recorded quantity of this product has a fractional part. */
    public function hasFractionalHistory(): bool
    {
        $checks = [
            ['stock_movements', 'quantity'],
            ['purchase_items', 'quantity'],
            ['distribution_items', 'quantity_sent'],
            ['distribution_items', 'quantity_received'],
            ['sale_items', 'quantity'],
            ['saloon_sales', 'product_quantity'],
        ];

        foreach ($checks as [$table, $column]) {
            if (DB::table($table)->where('product_id', $this->id)->whereRaw("{$column} <> trunc({$column})")->exists()) {
                return true;
            }
        }

        return false;
    }

    public function priceTierFor(string $quantity): string
    {
        return bccomp($quantity, (string) $this->wholesale_threshold, 3) >= 0 ? 'wholesale' : 'retail';
    }

    public function priceFor(string $quantity): float|string
    {
        return $this->priceTierFor($quantity) === 'wholesale'
            ? $this->wholesale_price
            : $this->retail_price;
    }
}
