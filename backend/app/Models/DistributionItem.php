<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DistributionItem extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['distribution_id', 'product_id', 'batch_id', 'quantity_sent', 'quantity_received'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
