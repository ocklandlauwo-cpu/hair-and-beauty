<?php

namespace App\Policies;

use App\Models\User;

class ReconciliationPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['admin', 'store_keeper', 'seller']);
    }

    public function create(User $user): bool
    {
        // Data scope: a reconciliation is for the seller's own shop (seller base role).
        return $user->hasPermission('reconciliations.submit') && $user->role === 'seller';
    }
}
