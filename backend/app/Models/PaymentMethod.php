<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** A way a business takes payment. `code` is stable and is what sales.payment_method stores. */
class PaymentMethod extends Model
{
    use BelongsToBusiness;

    public const TYPES = ['mobile_money', 'bank', 'cash'];

    protected $fillable = ['code', 'name', 'type', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'business_id' => 'integer',
        ];
    }
}
