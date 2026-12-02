<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ManagesRoles;
use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /roles/{role}: roles.manage; the built-in Administrator is locked (403); a built-in Store
 * Keeper or Seller keeps its name and base role (422 builtin_role_locked) but its permissions may
 * change; a custom role's base role never changes. The actor holds every key the role has now and
 * every key it is given.
 */
class UpdateRoleRequest extends FormRequest
{
    use ManagesRoles;

    public function authorize(): bool
    {
        $this->assertCanManageRoles();

        $role = $this->route('role');
        if ($role instanceof Role) {
            $this->assertNotAdministrator($role);
            $this->assertCoversRole($role);
            $this->assertCoversRequestedKeys($role->base_role);

            if ($role->is_builtin && ($this->changes('name', $role->name) || $this->changes('base_role', $role->base_role))) {
                throw self::builtinLocked(422);
            }
        }

        return true;
    }

    public function rules(): array
    {
        $role = $this->route('role');

        return [
            'name' => ['sometimes', 'required', ...$this->nameRules($role?->id)],
            'base_role' => ['sometimes', 'string', function (string $attribute, mixed $value, \Closure $fail) use ($role) {
                if ($role instanceof Role && $value !== $role->base_role) {
                    $fail("A role's base role can't be changed.");
                }
            }],
            'permissions' => ['sometimes', ...$this->permissionRules($role?->base_role)],
        ];
    }

    /** Whether $field is sent with a value other than $current (names compared trimmed). */
    private function changes(string $field, string $current): bool
    {
        if (! $this->has($field)) {
            return false;
        }
        $value = $this->input($field);

        return ! is_string($value) || trim($value) !== $current;
    }
}
