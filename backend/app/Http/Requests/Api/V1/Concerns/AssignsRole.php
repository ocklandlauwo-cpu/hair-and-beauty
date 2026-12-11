<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Role;
use App\Support\Permissions;

/**
 * role_id on the user requests: a role of the actor's business (RLS and the business scope make
 * any other business's role invisible, so its id fails validation with 422). users.role follows
 * the role's base role; a `role` sent with role_id must equal it. `role` without role_id is the
 * old form and means that base's built-in role.
 *
 * By business type: a vehicle business's users all have base role admin (its roles are admin-based)
 * and no shop (location_id null); anything else is a 422.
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
                    } elseif (is_string($value) && ! $this->baseOfBusinessType($value)) {
                        $fail(self::BASE_OF_OTHER_TYPE_MESSAGE);
                    }
                },
            ],
            'role_id' => ['sometimes', 'integer',
                function (string $attribute, mixed $value, \Closure $fail) {
                    $role = $this->requestedRole();
                    if ($role === null) {
                        $fail('The selected role is invalid.');
                    } elseif (! $this->baseOfBusinessType($role->base_role)) {
                        $fail(self::BASE_OF_OTHER_TYPE_MESSAGE);
                    }
                },
            ],
        ];
    }

    /** location_id: a vehicle business's users have no shop. */
    protected function locationOfTypeRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if ($value !== null && $this->actorBusinessType() === 'vehicle') {
                $fail("Users of this type of business aren't assigned to a shop.");
            }
        };
    }

    private const BASE_OF_OTHER_TYPE_MESSAGE = "This role isn't available for this type of business.";

    private ?string $actorBusinessType = null;

    protected function actorBusinessType(): string
    {
        return $this->actorBusinessType ??= Permissions::businessType((int) $this->user()->business_id);
    }

    private function baseOfBusinessType(string $base): bool
    {
        return ! in_array($base, Role::BASE_ROLES, true)
            || in_array($base, Permissions::basesForType($this->actorBusinessType()), true);
    }
}
