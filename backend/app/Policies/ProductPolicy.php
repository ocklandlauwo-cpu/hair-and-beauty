<?php

namespace App\Policies;

use App\Models\User;

class ProductPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['admin', 'store_keeper', 'seller']);
    }

    public function view(User $user): bool
    {
        return in_array($user->role, ['admin', 'store_keeper', 'seller']);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('products.manage');
    }

    public function update(User $user): bool
    {
        return $user->hasPermission('products.manage');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermission('products.manage');
    }

    public function manageBatches(User $user): bool
    {
        return $user->hasPermission('batches.manage');
    }
}
