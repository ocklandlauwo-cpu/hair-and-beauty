<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One wasted product of a wastage entry; unit_cost is fixed at approval (average cost). */
class WastageLine extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;

    protected $fillable = ['wastage_entry_id', 'product_id', 'quantity', 'unit_cost'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
