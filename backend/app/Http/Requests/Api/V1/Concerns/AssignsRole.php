<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Role;

/**
 * role_id on the user requests: a role of the actor's business (RLS and the business scope make
 * any other business's role invisible, so its id fails validation with 422). users.role follows
 * the role's base role; a `role` sent with role_id must equal it. `role` without role_id is the
 * old form and means that base's built-in role.
 */
trait AssignsRole
{
    private Role|false|null $requestedRole = null;

    /** The role named by role_id, or null when none is sent or it is not a visible role. */
    public function requestedRole(): ?Role
    {
        if ($this->requestedRole === null) {
            $id = $this->input('role_id');
            $valid = is_int($id) || (is_string($id) && ctype_digit($id));
            $this->requestedRole = ($valid ? Role::find((int) $id) : null) ?? false;
        }

        return $this->requestedRole ?: null;
    }

    /** @return array<string, array<int, mixed>> */
    protected function roleRules(bool $creating): array
    {
        return [
            'role' => [$creating ? 'required_without:role_id' : 'sometimes', 'string', 'in:admin,store_keeper,seller',
                function (string $attribute, mixed $value, \Closure $fail) {
                    $role = $this->requestedRole();
                    if ($role !== null && $value !== $role->base_role) {
                        $fail('The role does not match the base role of the chosen role.');
                    }
                },
            ],
            'role_id' => ['sometimes', 'integer',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if ($this->requestedRole() === null) {
                        $fail('The selected role is invalid.');
                    }
                },
            ],
        ];
    }
}
