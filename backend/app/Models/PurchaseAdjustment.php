<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit row for one purchase correction (edit_line, add_line, delete_line, delete_purchase).
 * purchase_item_id has no FK: the row outlives a deleted line.
 */
class PurchaseAdjustment extends Model
{
    use BelongsToBusiness;

    public const ACTIONS = ['edit_line', 'add_line', 'delete_line', 'delete_purchase'];

    protected $fillable = ['purchase_id', 'purchase_item_id', 'action', 'old', 'new', 'allocations', 'reason', 'performed_by'];

    protected function casts(): array
    {
        return [
            'old' => 'array',
            'new' => 'array',
            'allocations' => 'array',
        ];
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
