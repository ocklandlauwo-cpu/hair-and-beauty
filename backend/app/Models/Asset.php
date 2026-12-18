<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** A stationery business's machine or other asset, depreciated straight line by the month. */
class Asset extends Model
{
    use BelongsToBusiness;

    public const KINDS = [
        'photocopier' => 'Photocopier', 'printer' => 'Printer', 'binding_machine' => 'Binding machine',
        'laminator' => 'Laminator', 'scanner' => 'Scanner', 'camera' => 'Camera', 'computer' => 'Computer',
        'ups' => 'UPS', 'paper_cutter' => 'Paper cutter', 'other' => 'Other',
    ];

    public const STATUSES = ['in_use', 'under_repair', 'retired'];

    protected $fillable = [
        'location_id', 'code', 'name', 'kind', 'serial_number', 'purchase_date', 'cost', 'residual_value',
        'useful_life_months', 'warranty_expires_on', 'status', 'retired_on', 'has_bw_counter', 'has_colour_counter', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date', 'warranty_expires_on' => 'date', 'retired_on' => 'date',
            'cost' => 'decimal:2', 'residual_value' => 'decimal:2', 'useful_life_months' => 'integer',
            'has_bw_counter' => 'boolean', 'has_colour_counter' => 'boolean',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function maintenance(): HasMany
    {
        return $this->hasMany(AssetMaintenance::class);
    }

    /**
     * Book value on $asOf: cost − (cost − residual) × min(full months in use ÷ useful life, 1).
     * Before the purchase date it is the cost; a retired asset stops depreciating on retirement.
     */
    public function bookValue(?CarbonInterface $asOf = null): string
    {
        $asOf = Carbon::parse($asOf ?? today())->startOfDay();
        if ($this->retired_on !== null && $asOf->gt($this->retired_on)) {
            $asOf = Carbon::parse($this->retired_on);
        }
        $purchased = Carbon::parse($this->purchase_date)->startOfDay();
        $months = $asOf->lt($purchased) ? 0 : (int) $purchased->diffInMonths($asOf);
        $used = min($months, $this->useful_life_months);
        $depreciable = bcsub((string) $this->cost, (string) $this->residual_value, 2);
        $depreciated = bcdiv(bcmul($depreciable, (string) $used, 4), (string) $this->useful_life_months, 4);

        return bcadd(bcsub((string) $this->cost, $depreciated, 4), '0.005', 2);
    }
}
