<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Models\User;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    private const FIELDS = ['id', 'name', 'email', 'phone', 'role', 'location_id', 'is_active'];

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

        $user = DB::transaction(function () use ($request, $data) {
            // An inactive user does not count towards the limit.
            if ((bool) ($data['is_active'] ?? true)) {
                Entitlements::forUser($request->user())->lockAndAssertCanAdd('users');
            }

            return User::create($data);
        });

        return response()->json(['data' => $user->only(self::FIELDS)], 201);
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        $this->authorize('update', $user);
        $data = $request->validated();

        DB::transaction(function () use ($request, $user, $data) {
            // Reactivating adds an active user. Re-read under the lock in case a
            // concurrent request already reactivated this one.
            if ((bool) ($data['is_active'] ?? false) && ! $user->is_active) {
                $entitlements = Entitlements::forUser($request->user());
                $entitlements->lock();
                if (! $user->refresh()->is_active) {
                    $entitlements->assertCanAdd('users');
                }
            }

            $user->update($data);
        });

        return response()->json(['data' => $user->fresh()->only(self::FIELDS)]);
    }
}
