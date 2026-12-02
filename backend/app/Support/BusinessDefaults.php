<?php

namespace App\Support;

use App\Models\PaymentMethod;
use App\Models\Role;
use LogicException;

/**
 * What every new business starts with: the three built-in roles (Store Keeper and Seller with their
 * DEFAULTS, Administrator storing [] as it holds every key) and the five payment methods.
 *
 * Run it inside the business's context (BusinessContext::run, role admin: RLS allows only admin
 * writes on both tables). It is idempotent: an existing built-in role or payment method code is
 * left as it is. The users_resolve_role trigger can still create a missing built-in on demand.
 */
final class BusinessDefaults
{
    /** base role → built-in role name (the same names the migrations and the trigger use) */
    public const ROLE_NAMES = ['admin' => 'Administrator', 'store_keeper' => 'Store Keeper', 'seller' => 'Seller'];

    /** [code, name, type], in sort order (sort_order 1..5) */
    public const PAYMENT_METHODS = [
        ['nmb', 'NMB', 'bank'],
        ['airtel', 'Airtel', 'mobile_money'],
        ['vodacom', 'Vodacom', 'mobile_money'],
        ['tigo', 'Tigo', 'mobile_money'],
        ['cash', 'Cash', 'cash'],
    ];

    /** @return array<string, Role> base role → the business's built-in role */
    public static function seed(): array
    {
        if (BusinessContext::id() === null) {
            throw new LogicException('BusinessDefaults::seed() must run inside a business context.');
        }

        $roles = [];
        foreach (self::ROLE_NAMES as $base => $name) {
            $roles[$base] = Role::where('base_role', $base)->where('is_builtin', true)->first()
                ?? Role::create([
                    'name' => $name,
                    'base_role' => $base,
                    'permissions' => $base === 'admin' ? [] : Permissions::DEFAULTS[$base],
                    'is_builtin' => true,
                ]);
        }

        foreach (self::PAYMENT_METHODS as $i => [$code, $name, $type]) {
            PaymentMethod::firstOrCreate(['code' => $code], [
                'name' => $name, 'type' => $type, 'is_active' => true, 'sort_order' => $i + 1,
            ]);
        }

        return $roles;
    }
}
