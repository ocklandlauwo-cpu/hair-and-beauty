<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\DuplicateUser;
use App\Support\Permissions;
use App\Support\Subscription\Entitlements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    private const FIELDS = ['id', 'name', 'email', 'phone', 'role', 'role_id', 'location_id', 'is_active'];

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', User::class);
        $paginator = User::orderBy('name')->paginate(50);
        $arr = $paginator->toArray();

        return response()->json([
            'data' => array_map(fn ($u) => collect($u)->only(self::FIELDS)->all(), $arr['data']),
            'meta' => [
                'current_page' => $arr['current_page'],
                'last_page' => $arr['last_page'],
                'per_page' => $arr['per_page'],
                'total' => $arr['total'],
            ],
        ]);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $data = $request->validated();
        $role = $request->requestedRole();

        try {
            $user = $this->createUser($request, $data, $role);
        } catch (UniqueConstraintViolationException $e) {
            throw DuplicateUser::toValidation($e);
        }

        return response()->json(['data' => $user->fresh()->only(self::FIELDS)], 201);
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $this->authorize('update', $user);
        $data = $request->validated();
        $role = $request->requestedRole();

        try {
            DB::transaction(function () use ($request, $user, $data, $role) {
                // Reactivating adds an active user. Re-read under the lock in case a
                // concurrent request already reactivated this one.
                if ((bool) ($data['is_active'] ?? false) && ! $user->is_active) {
                    $entitlements = Entitlements::forUser($request->user());
                    $entitlements->lock();
                    if (! $user->refresh()->is_active) {
                        $entitlements->assertCanAdd('users');
                    }
                }

                $user->fill(Arr::except($data, ['role_id']));
                // With role_id the base role follows the role. With `role` alone a changed base role
                // moves the user to that base's built-in role (users_resolve_role trigger); the same
                // base role keeps the user's role.
                if ($role !== null) {
                    $user->role = $role->base_role;
                    $user->role_id = $role->id;
                }

                $this->assertKeepsAnAdministrator($user);

                $user->save();
            });
        } catch (UniqueConstraintViolationException $e) {
            throw DuplicateUser::toValidation($e);
        }
        Permissions::forget($user);

        return response()->json(['data' => $user->fresh()->only(self::FIELDS)]);
    }

    /**
     * A business always keeps an active user on its built-in Administrator role: moving the last
     * one to another role, or deactivating them, is refused with 422 last_admin. The business's
     * active Administrator users are locked (FOR UPDATE) so two concurrent changes can't both pass.
     */
    private function assertKeepsAnAdministrator(User $user): void
    {
        $adminRoleId = Role::where('base_role', 'admin')->where('is_builtin', true)->value('id');
        if ($adminRoleId === null) {
            return;
        }
        $adminRoleId = (int) $adminRoleId;

        $wasAdministrator = (int) $user->getOriginal('role_id') === $adminRoleId && (bool) $user->getOriginal('is_active');
        // A changed base role with an untouched role_id leaves the built-in Administrator (trigger).
        $staysAdministrator = $user->is_active
            && (int) $user->role_id === $adminRoleId
            && ! ($user->isDirty('role') && ! $user->isDirty('role_id'));
        if (! $wasAdministrator || $staysAdministrator) {
            return;
        }

        // Lock every active Administrator (this user too), in id order, then count the others.
        $others = User::where('role_id', $adminRoleId)
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->reject(fn ($id) => (int) $id === $user->id);

        if ($others->isEmpty()) {
            throw new HttpResponseException(response()->json([
                'code' => 'last_admin',
                'message' => 'This is the last active Administrator. Give another user the Administrator role first.',
            ], 422));
        }
    }

    private function createUser(StoreUserRequest $request, array $data, ?Role $role): User
    {
        return DB::transaction(function () use ($request, $data, $role) {
            // An inactive user does not count towards the limit.
            if ((bool) ($data['is_active'] ?? true)) {
                Entitlements::forUser($request->user())->lockAndAssertCanAdd('users');
            }

            $user = new User(Arr::except($data, ['role_id']));
            // With role_id the base role follows the role; with `role` alone the users_resolve_role
            // trigger gives the user that base's built-in role.
            if ($role !== null) {
                $user->role = $role->base_role;
                $user->role_id = $role->id;
            }
            $user->save();

            return $user;
        });
    }
}
