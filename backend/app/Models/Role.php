<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A business's own role: a name, a base role (what RLS sees) and a list of permission keys.
 * Not the spatie role (that table is now spatie_roles).
 */
class Role extends Model
{
    use BelongsToBusiness;

    public const BASE_ROLES = ['admin', 'store_keeper', 'seller'];

    protected $fillable = ['name', 'base_role', 'permissions', 'is_builtin'];

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'is_builtin' => 'boolean',
            'business_id' => 'integer',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'role_id');
    }
}
