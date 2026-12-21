<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product (base or pack) or service line of a customer order, at the quoted price. */
class CustomerOrderLine extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;

    protected $fillable = ['customer_order_id', 'product_id', 'service_id', 'unit', 'quantity', 'duplex', 'unit_price', 'line_total'];

    protected function casts(): array
    {
        return ['duplex' => 'boolean', 'unit_price' => 'decimal:2', 'line_total' => 'decimal:2'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
