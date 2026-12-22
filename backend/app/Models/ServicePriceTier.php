<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** A service's bulk price from min_quantity units up (P2-5). */
class ServicePriceTier extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;

    protected $fillable = ['service_id', 'min_quantity', 'price'];

    protected function casts(): array
    {
        return ['min_quantity' => 'integer', 'price' => 'decimal:2'];
    }
}
