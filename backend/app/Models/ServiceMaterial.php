<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One recipe line: a product a service uses per charged unit (per sheet for duplex paper). */
class ServiceMaterial extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;

    protected $fillable = ['service_id', 'product_id', 'quantity', 'per_sheet'];

    protected function casts(): array
    {
        return ['per_sheet' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Base units used for $units charged units. A per-sheet line on a duplex sale uses one sheet
     * for two sides: sheets = ceil(sides ÷ 2).
     */
    public function usedFor(string $units, bool $duplex): string
    {
        $sheets = $this->per_sheet && $duplex
            ? (string) (int) ceil(((float) $units) / 2)
            : $units;

        return bcmul((string) $this->quantity, $sheets, 3);
    }
}
