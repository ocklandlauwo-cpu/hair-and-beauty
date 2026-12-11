<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ManagesRoles;
use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;

/** POST /roles: roles.manage, and the actor holds every key the new role is given. */
class StoreRoleRequest extends FormRequest
{
    use ManagesRoles;

    public function authorize(): bool
    {
        $this->assertCanManageRoles();
        $this->assertCoversRequestedKeys($this->input('base_role'));

        return true;
    }

    public function rules(): array
    {
        $base = $this->input('base_role');

        return [
            'name' => ['required', ...$this->nameRules(null)],
            'base_role' => ['required', 'string', 'in:'.implode(',', Role::BASE_ROLES), ...$this->baseRoleOfTypeRules()],
            'permissions' => ['present', ...$this->permissionRules(is_string($base) ? $base : null)],
        ];
    }
}
