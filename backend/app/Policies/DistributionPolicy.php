<?php

namespace App\Policies;

use App\Models\Distribution;
use App\Models\User;

class DistributionPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['admin', 'store_keeper', 'seller']);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('distributions.create');
    }

    public function confirm(User $user, Distribution $distribution): bool
    {
        // Data scope: only the destination shop's seller (seller base role) receives into it.
        return $user->hasPermission('distributions.confirm')
            && $user->role === 'seller'
            && $distribution->status === 'pending'
            && $distribution->to_location_id === $user->location_id;
    }

    public function revert(User $user, Distribution $distribution): bool
    {
        return $user->hasPermission('distributions.revert')
            && in_array($distribution->status, ['confirmed', 'discrepancy']);
    }

    public function cancel(User $user, Distribution $distribution): bool
    {
        return $user->hasPermission('distributions.revert')
            && $distribution->status === 'pending';
    }
}
