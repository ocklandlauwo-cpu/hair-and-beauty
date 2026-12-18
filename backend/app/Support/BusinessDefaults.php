<?php

namespace App\Support;

use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\VehicleType;
use LogicException;

/**
 * What every new business starts with: the three built-in roles (Store Keeper and Seller with their
 * DEFAULTS, Administrator storing [] as it holds every key) and the five payment methods.
 * A vehicle business gets only the built-in Administrator (its roles are admin-based), the payment
 * methods and the three vehicle types.
 *
 * Run it inside the business's context (BusinessContext::run, role admin: RLS allows only admin
 * writes on both tables). It is idempotent: an existing built-in role or payment method code is
 * left as it is (a vehicle type by name). The users_resolve_role trigger can still create a missing
 * built-in on demand.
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

    /** The vehicle types every vehicle business starts with. */
    public const VEHICLE_TYPES = ['Motorcycle', 'Bajaj', 'Coaster'];

    /**
     * @param  string  $type  the business type (Business::TYPES)
     * @return array<string, Role> base role → the business's built-in role
     */
    public static function seed(string $type = 'retail'): array
    {
        if (BusinessContext::id() === null) {
            throw new LogicException('BusinessDefaults::seed() must run inside a business context.');
        }

        $roles = [];
        foreach (array_intersect_key(self::ROLE_NAMES, array_flip(Permissions::basesForType($type))) as $base => $name) {
            $roles[$base] = Role::where('base_role', $base)->where('is_builtin', true)->first()
                ?? Role::create([
                    'name' => $name,
                    'base_role' => $base,
                    'permissions' => $base === 'admin' ? [] : array_values(array_unique([...Permissions::DEFAULTS[$base], ...Permissions::TYPE_DEFAULTS[$type][$base] ?? []])),
                    'is_builtin' => true,
                ]);
        }

        foreach (self::PAYMENT_METHODS as $i => [$code, $name, $methodType]) {
            PaymentMethod::firstOrCreate(['code' => $code], [
                'name' => $name, 'type' => $methodType, 'is_active' => true, 'sort_order' => $i + 1,
            ]);
        }

        if ($type === 'vehicle') {
            foreach (self::VEHICLE_TYPES as $name) {
                VehicleType::firstOrCreate(['name' => $name], ['is_active' => true]);
            }
        }

        return $roles;
    }
}
