<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class SaloonService extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['name', 'uses_product', 'is_active'];

    protected function casts(): array
    {
        return ['uses_product' => 'boolean', 'is_active' => 'boolean'];
    }
}
