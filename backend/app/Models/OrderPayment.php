<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money received for (or refunded on) a customer order. Voided, never deleted. */
class OrderPayment extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;

    protected $fillable = ['customer_order_id', 'location_id', 'kind', 'amount', 'payment_method', 'paid_on', 'received_by', 'voided_at', 'voided_by', 'void_reason'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date', 'voided_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
