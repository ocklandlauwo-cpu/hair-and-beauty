<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\DestroyRoleRequest;
use App\Http\Requests\Api\V1\StoreRoleRequest;
use App\Http\Requests\Api\V1\UpdateRoleRequest;
use App\Models\Role;
use App\Support\BusinessDefaults;
use App\Support\Permissions;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The business's own roles (Project 4). Writes need roles.manage (see the Store/Update/DestroyRole
 * requests); reads (the role list and the permission catalogue) also serve users.manage holders,
 * so the user form can offer the roles. RLS and the business scope hide other businesses' roles.
 */
class RoleController extends Controller
{
    private const BASE_LABELS = BusinessDefaults::ROLE_NAMES;

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->deniedRead($request)) {
            return $denied;
        }

        $order = array_flip(Role::BASE_ROLES);
        $roles = Role::withCount('users')->get()
            ->sortBy(fn (Role $r) => [$r->is_builtin ? 0 : 1, $r->is_builtin ? $order[$r->base_role] : 0, mb_strtolower($r->name)])
            ->values();

        return response()->json(['data' => $roles->map(fn (Role $r) => $this->payload($r))->all()]);
    }

    /**
     * GET /permissions: the catalogue the role editor is built from, of the business's type only
     * (its keys, the groups holding them and the base roles it may use).
     */
    public function permissions(Request $request): JsonResponse
    {
        if ($denied = $this->deniedRead($request)) {
            return $denied;
        }

        $type = $this->businessType($request);

        return response()->json(['data' => [
            'groups' => Permissions::groupsForType($type),
            'base_roles' => array_map(fn (string $base) => [
                'key' => $base,
                'label' => self::BASE_LABELS[$base],
                'grantable' => Permissions::grantableFor($base, $type),
                'fixed' => Permissions::fixedFor($base, $type),
            ], array_values(array_intersect(Role::BASE_ROLES, Permissions::basesForType($type)))),
            'permissions' => Permissions::catalogue($type),
        ]]);
    }

    public function store(StoreRoleRequest $request): JsonResponse
    {
        $data = $request->validated();
        $type = $this->businessType($request);

        $role = $this->saving(fn () => Role::create([
            'name' => $data['name'],
            'base_role' => $data['base_role'],
            'permissions' => Permissions::toStore($data['base_role'], $data['permissions'], $type),
            'is_builtin' => false,
        ]));
        Permissions::forget();

        return response()->json(['data' => $this->payload($role->loadCount('users'))], 201);
    }

    public function update(UpdateRoleRequest $request, Role $role): JsonResponse
    {
        $data = $request->validated();

        if (array_key_exists('name', $data)) {
            $role->name = $data['name'];
        }
        if (array_key_exists('permissions', $data)) {
            $role->permissions = Permissions::toStore($role->base_role, $data['permissions'], $this->businessType($request));
        }
        $this->saving(fn () => $role->save());
        Permissions::forget();

        return response()->json(['data' => $this->payload($role->loadCount('users'))]);
    }

    public function destroy(DestroyRoleRequest $request, Role $role): JsonResponse
    {
        if ($role->users()->exists()) {
            return $this->roleInUse($role);
        }

        try {
            DB::transaction(fn () => $role->delete());
        } catch (QueryException $e) {
            // A user was given the role meanwhile (users.role_id FK, ON DELETE RESTRICT).
            if ($e->getCode() === '23503') {
                return $this->roleInUse($role);
            }
            throw $e;
        }
        Permissions::forget();

        return response()->json(null, 204);
    }

    /** @return array{id: int, name: string, base_role: string, is_builtin: bool, locked: bool, permissions: list<string>, users_count: int} */
    private function payload(Role $role): array
    {
        return [
            'id' => $role->id,
            'name' => $role->name,
            'base_role' => $role->base_role,
            'is_builtin' => $role->is_builtin,
            // The built-in Administrator: nothing about it can change.
            'locked' => $role->is_builtin && $role->base_role === 'admin',
            'permissions' => Permissions::shownFor($role),
            'users_count' => (int) ($role->users_count ?? 0),
        ];
    }

    private function businessType(Request $request): string
    {
        return Permissions::businessType((int) $request->user()->business_id);
    }

    private function deniedRead(Request $request): ?JsonResponse
    {
        $user = $request->user();

        return $user->hasPermission('roles.manage') || $user->hasPermission('users.manage')
            ? null
            : Permissions::deniedResponse('roles.manage');
    }

    /** Runs a role write; a name taken meanwhile (unique lower(name) index) is a 422, not a 500. */
    private function saving(callable $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A role with this name already exists.']);
        }
    }

    private function roleInUse(Role $role): JsonResponse
    {
        return response()->json([
            'code' => 'role_in_use',
            'message' => "This role still has users. Move them to another role before deleting it.",
            'users_count' => $role->users()->count(),
        ], 422);
    }
}
