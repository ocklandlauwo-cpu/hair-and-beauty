<?php

namespace App\Policies;

use App\Models\User;

class CategoryPolicy
{
    public function create(User $user): bool
    {
        return $user->hasPermission('categories.manage');
    }

    public function update(User $user): bool
    {
        return $user->hasPermission('categories.manage');
    }
}
