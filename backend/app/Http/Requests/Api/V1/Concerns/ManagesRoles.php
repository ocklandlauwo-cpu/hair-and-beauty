<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Role;
use App\Support\Permissions;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Shared by the roles write requests: the roles.manage gate, the built-in role locks, the name and
 * permission rules, and no escalation (an actor may not write a role holding keys they lack).
 */
trait ManagesRoles
{
    use PreventsPrivilegeEscalation;

    public const BUILTIN_LOCKED_MESSAGE = "Built-in roles can't be renamed, rebased or deleted, and the Administrator role can't be changed.";

    /** 403 permission_denied (roles.manage) unless the actor holds it. */
    protected function assertCanManageRoles(): void
    {
        if (! $this->user()->hasPermission('roles.manage')) {
            throw new HttpResponseException(Permissions::deniedResponse('roles.manage'));
        }
    }

    /** The built-in Administrator is never changed or deleted: 403 builtin_role_locked. */
    protected function assertNotAdministrator(Role $role): void
    {
        if ($role->is_builtin && $role->base_role === 'admin') {
            throw self::builtinLocked(403);
        }
    }

    protected static function builtinLocked(int $status): HttpResponseException
    {
        return new HttpResponseException(response()->json([
            'code' => 'builtin_role_locked',
            'message' => self::BUILTIN_LOCKED_MESSAGE,
        ], $status));
    }

    /**
     * The actor must hold every grantable key requested for a role on $base (others, and keys of
     * another business type, fail validation).
     */
    protected function assertCoversRequestedKeys(mixed $base): void
    {
        $keys = $this->input('permissions');
        if (! is_string($base) || ! is_array($keys)) {
            return;
        }

        $keys = array_values(array_intersect(Permissions::grantableFor($base, $this->businessType()), array_filter($keys, 'is_string')));
        $this->assertCoversKeys($keys);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /** Name rules: unique in the business ignoring case (RLS and the scope limit Role to it). */
    protected function nameRules(?int $ignoreId): array
    {
        return ['string', 'min:1', 'max:60', function (string $attribute, mixed $value, \Closure $fail) use ($ignoreId) {
            if (! is_string($value)) {
                return;
            }
            $taken = Role::whereRaw('lower(name) = ?', [mb_strtolower($value)])
                ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
                ->exists();
            if ($taken) {
                $fail('A role with this name already exists.');
            }
        }];
    }

    /** The actor's business type (Business::TYPES). */
    protected function businessType(): string
    {
        return Permissions::businessType((int) $this->user()->business_id);
    }

    /**
     * A base role the actor's business may use: a vehicle business has admin-based roles only.
     *
     * @return list<\Closure>
     */
    protected function baseRoleOfTypeRules(): array
    {
        return [function (string $attribute, mixed $value, \Closure $fail) {
            if (is_string($value) && in_array($value, Role::BASE_ROLES, true)
                && ! in_array($value, Permissions::basesForType($this->businessType()), true)) {
                $fail("This base role isn't available for this type of business.");
            }
        }];
    }

    /**
     * Every key must exist, be allowed for $base and be of the actor's business type
     * (fixed_by_base keys are accepted, then ignored).
     */
    protected function permissionRules(?string $base): array
    {
        return ['array', function (string $attribute, mixed $value, \Closure $fail) use ($base) {
            if (! is_array($value) || $base === null || ! in_array($base, Role::BASE_ROLES, true)) {
                return;
            }
            $allowed = Permissions::ofType(Permissions::allowedFor($base), $this->businessType());
            $bad = array_values(array_filter($value, fn ($key) => ! is_string($key) || ! in_array($key, $allowed, true)));
            if ($bad !== []) {
                $fail('These permissions can\'t be given to a role on this base role: '.implode(', ', array_map(fn ($k) => is_string($k) ? $k : json_encode($k), $bad)).'.');
            }
        }];
    }
}
