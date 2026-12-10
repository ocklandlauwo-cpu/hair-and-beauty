<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Guarantor extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['driver_id', 'full_name', 'phone', 'national_id', 'relationship', 'address', 'occupation', 'notes'];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
