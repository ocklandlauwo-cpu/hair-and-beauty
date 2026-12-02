<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ManagesRoles;
use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;

/**
 * DELETE /roles/{role}: roles.manage; built-ins are never deleted (Administrator 403, Store Keeper
 * and Seller 422 builtin_role_locked); the actor holds every key of the role.
 */
class DestroyRoleRequest extends FormRequest
{
    use ManagesRoles;

    public function authorize(): bool
    {
        $this->assertCanManageRoles();

        $role = $this->route('role');
        if ($role instanceof Role) {
            $this->assertNotAdministrator($role);
            if ($role->is_builtin) {
                throw self::builtinLocked(422);
            }
            $this->assertCoversRole($role);
        }

        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
