<?php

namespace App\Policies;

use App\Models\User;

class UserManagementPolicy
{
    /** Without users.manage always denied; holders fall through to the per-ability checks. */
    public function before(User $user): ?bool
    {
        return $user->hasPermission('users.manage') ? null : false;
    }

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    /** A business admin may only manage users of their own business, never platform users. */
    public function update(User $user, User $target): bool
    {
        return $target->business_id === $user->business_id && ! $target->isSuperAdmin();
    }
}
