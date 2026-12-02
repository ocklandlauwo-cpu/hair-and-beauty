<?php

namespace App\Policies;

use App\Models\Sale;
use App\Models\User;

class SalePolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['admin', 'store_keeper', 'seller']);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('sales.record');
    }

    /**
     * sales.revert, on a sale not yet reverted. Data scope: a user tied to a shop (seller base)
     * reverts only that shop's sales (RLS hides the others anyway); the admin base has no shop.
     */
    public function revert(User $user, Sale $sale): bool
    {
        return $user->hasPermission('sales.revert')
            && ($user->role === 'admin' || (int) $sale->location_id === (int) $user->location_id)
            && ! $sale->is_reverted;
    }
}
