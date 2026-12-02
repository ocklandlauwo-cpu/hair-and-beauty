<?php

namespace App\Policies;

use App\Models\User;

class SaloonToolPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('saloon.manage');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('saloon.manage');
    }
}
