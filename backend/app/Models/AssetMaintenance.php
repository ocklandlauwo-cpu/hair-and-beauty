<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One maintenance entry of an asset. Append-only; a cost is also an expense (expense_id). */
class AssetMaintenance extends Model
{
    use BelongsToBusiness;

    protected $table = 'asset_maintenance';

    public $timestamps = false;

    public const KINDS = ['service' => 'Service', 'repair' => 'Repair', 'part' => 'Part replaced', 'battery' => 'Battery'];

    protected $fillable = ['asset_id', 'maintenance_date', 'kind', 'description', 'cost', 'next_due_on', 'expense_id', 'recorded_by'];

    protected function casts(): array
    {
        return ['maintenance_date' => 'date', 'next_due_on' => 'date', 'cost' => 'decimal:2'];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
