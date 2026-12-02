<?php

namespace App\Policies;

use App\Models\User;

class PurchasePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('purchases.view');
    }

    public function view(User $user): bool
    {
        return $user->hasPermission('purchases.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('purchases.record');
    }
}
