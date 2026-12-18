<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A service line on a sale. Immutable, like sale_items (only created_at, set by the DB). */
class SaleService extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;

    protected $fillable = ['sale_id', 'service_id', 'quantity', 'duplex', 'unit_price', 'material_cost'];

    protected function casts(): array
    {
        return ['duplex' => 'boolean', 'unit_price' => 'decimal:2', 'material_cost' => 'decimal:2'];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
