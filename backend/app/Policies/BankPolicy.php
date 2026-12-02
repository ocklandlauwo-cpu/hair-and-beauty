<?php

namespace App\Policies;

use App\Models\User;

class BankPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('bank.manage');
    }

    /** The sales report (GET reports/sales) reads deposits too, under its own key. */
    public function viewSalesReport(User $user): bool
    {
        return $user->hasPermission('reports.sales');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('bank.manage');
    }

    public function delete(User $user): bool
    {
        return $user->hasPermission('bank.manage');
    }
}
