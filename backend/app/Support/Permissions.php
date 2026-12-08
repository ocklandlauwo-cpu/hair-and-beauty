<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;

/**
 * The permission catalogue and what a user holds.
 *
 * - ALL: key → label, group, and the base roles it may be granted to (allowed_bases). Keys that
 *   need whole-business data are admin-only; a base that RLS stops from doing the action is never
 *   allowed it.
 * - DEFAULTS: base role → keys, equal to what that base role can do today. The built-in Store
 *   Keeper and Seller store these; the built-in Administrator stores [] and holds every key.
 *
 * A user's keys are their role's stored keys, filtered to known keys allowed for their base role
 * (users.role, what RLS reads). The super admin holds every key, as the plan gates let them through.
 *
 * Memoised in the request attribute `user_permissions` (per user id) only while an HTTP request is
 * being handled (the request has a route); console code and jobs always read fresh. Writers of a
 * role or of a user's role call forget().
 */
final class Permissions
{
    public const ATTRIBUTE = 'user_permissions';

    public const GROUPS = ['Sales', 'Purchases', 'Stock', 'Products', 'Customers', 'Money', 'Reports', 'People', 'Business'];

    private const ADMIN_ONLY = ['admin'];

    private const ADMIN_KEEPER = ['admin', 'store_keeper'];

    private const ADMIN_SELLER = ['admin', 'seller'];

    private const ANY_BASE = ['admin', 'store_keeper', 'seller'];

    /**
     * fixed_by_base: the key is decided by the base role (pure data scope: RLS and the base role
     * decide), not by the role. It can't be granted or removed in a role: role writes ignore it and
     * store it iff it is in DEFAULTS[base]; role payloads show it the same way.
     *
     * @var array<string, array{label: string, group: string, allowed_bases: list<string>, fixed_by_base?: true}>
     */
    public const ALL = [
        'sales.record' => ['label' => 'Record sales', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER],
        'sales.discount' => ['label' => 'Give a discount on a sale', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER],
        'sales.price_override' => ['label' => 'Change the price on a sale', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER],
        'sales.revert' => ['label' => 'Revert sales', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER],
        'sales.view_all' => ['label' => 'View the sales of every shop', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_KEEPER, 'fixed_by_base' => true],

        'purchases.view' => ['label' => 'View purchases', 'group' => 'Purchases', 'allowed_bases' => self::ADMIN_KEEPER],
        'purchases.record' => ['label' => 'Record purchases', 'group' => 'Purchases', 'allowed_bases' => self::ADMIN_KEEPER],
        'purchases.correct' => ['label' => 'Correct or delete purchases', 'group' => 'Purchases', 'allowed_bases' => self::ADMIN_ONLY],

        'stock.view' => ['label' => 'View stock', 'group' => 'Stock', 'allowed_bases' => self::ANY_BASE, 'fixed_by_base' => true],
        'stock.adjust' => ['label' => 'Adjust stock counts', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_ONLY],
        'distributions.create' => ['label' => 'Send stock to shops', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_KEEPER],
        'distributions.confirm' => ['label' => 'Confirm stock received at the shop', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_SELLER],
        'distributions.revert' => ['label' => 'Revert or cancel distributions', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_KEEPER],

        'products.manage' => ['label' => 'Add, edit and delete products', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY],
        'products.set_prices' => ['label' => 'Set product prices', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY],
        'batches.manage' => ['label' => 'Add product batches', 'group' => 'Products', 'allowed_bases' => self::ADMIN_KEEPER],
        'categories.manage' => ['label' => 'Manage categories', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY],
        'providers.manage' => ['label' => 'Manage service providers', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY],

        'clients.create' => ['label' => 'Add clients', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_SELLER],
        'clients.manage' => ['label' => 'Edit and delete clients', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_ONLY],
        'sms.send' => ['label' => 'Send SMS to customers', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_ONLY],

        'expenses.record' => ['label' => 'Record expenses', 'group' => 'Money', 'allowed_bases' => self::ANY_BASE],
        'expenses.view_all' => ['label' => 'View the expenses of every shop', 'group' => 'Money', 'allowed_bases' => self::ADMIN_KEEPER, 'fixed_by_base' => true],
        'reconciliations.submit' => ['label' => 'Submit the daily reconciliation', 'group' => 'Money', 'allowed_bases' => self::ADMIN_SELLER],
        'reconciliations.verify' => ['label' => 'Verify reconciliations', 'group' => 'Money', 'allowed_bases' => self::ADMIN_ONLY],
        'bank.manage' => ['label' => 'Bank deposits and withdrawals', 'group' => 'Money', 'allowed_bases' => self::ADMIN_ONLY],

        'reports.pnl' => ['label' => 'View profit and loss', 'group' => 'Reports', 'allowed_bases' => self::ANY_BASE],
        'reports.sales' => ['label' => 'View the sales report', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_ONLY],
        'reports.download' => ['label' => 'Download weekly and monthly reports', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_KEEPER],
        'reports.insights' => ['label' => 'View AI reports and charts', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_ONLY],
        'dashboard.business' => ['label' => 'View the business dashboard', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_ONLY, 'fixed_by_base' => true],

        'users.manage' => ['label' => 'Manage users', 'group' => 'People', 'allowed_bases' => self::ADMIN_ONLY],
        'roles.manage' => ['label' => 'Manage roles', 'group' => 'People', 'allowed_bases' => self::ADMIN_ONLY],
        'attendance.clock' => ['label' => 'Clock in and out', 'group' => 'People', 'allowed_bases' => self::ANY_BASE],
        'attendance.view_all' => ['label' => "View everyone's attendance", 'group' => 'People', 'allowed_bases' => self::ADMIN_KEEPER],

        'settings.manage' => ['label' => 'Manage business settings, shops and subscription', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY],
        'news.manage' => ['label' => 'Publish news', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY],
        'saloon.record' => ['label' => 'Record saloon sales', 'group' => 'Business', 'allowed_bases' => self::ADMIN_SELLER],
        'saloon.manage' => ['label' => 'Manage saloon services and tools', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY],
    ];

    /** @var array<string, list<string>> base role → keys it holds today (catalogue order) */
    public const DEFAULTS = [
        'admin' => [
            'sales.record', 'sales.discount', 'sales.price_override', 'sales.revert', 'sales.view_all',
            'purchases.view', 'purchases.record', 'purchases.correct',
            'stock.view', 'stock.adjust', 'distributions.create', 'distributions.confirm', 'distributions.revert',
            'products.manage', 'products.set_prices', 'batches.manage', 'categories.manage', 'providers.manage',
            'clients.create', 'clients.manage', 'sms.send',
            'expenses.record', 'expenses.view_all', 'reconciliations.submit', 'reconciliations.verify', 'bank.manage',
            'reports.pnl', 'reports.sales', 'reports.download', 'reports.insights', 'dashboard.business',
            'users.manage', 'roles.manage', 'attendance.clock', 'attendance.view_all',
            'settings.manage', 'news.manage', 'saloon.record', 'saloon.manage',
        ],
        'store_keeper' => [
            'sales.view_all',
            'purchases.view', 'purchases.record',
            'stock.view', 'distributions.create', 'distributions.revert',
            'batches.manage',
            'expenses.record', 'expenses.view_all',
            'reports.pnl', 'reports.download',
            'attendance.clock', 'attendance.view_all',
        ],
        'seller' => [
            'sales.record', 'sales.discount', 'sales.price_override',
            'stock.view', 'distributions.confirm',
            'clients.create',
            'expenses.record', 'reconciliations.submit',
            'reports.pnl',
            'attendance.clock',
            'saloon.record',
        ],
    ];

    public const DENIED_MESSAGE = "You don't have permission to do this.";

    /** @return list<string> every key, in catalogue order */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return list<string> the keys a role on $base may be granted, in catalogue order */
    public static function allowedFor(string $base): array
    {
        return array_keys(array_filter(self::ALL, fn (array $def) => in_array($base, $def['allowed_bases'], true)));
    }

    public static function isFixedByBase(string $key): bool
    {
        return (self::ALL[$key]['fixed_by_base'] ?? false) === true;
    }

    /** @return list<string> the fixed_by_base keys a role on $base holds (those in DEFAULTS[$base]) */
    public static function fixedFor(string $base): array
    {
        return array_values(array_filter(self::DEFAULTS[$base] ?? [], fn (string $key) => self::isFixedByBase($key)));
    }

    /** @return list<string> the keys a role on $base may be given or refused (allowed and not fixed_by_base) */
    public static function grantableFor(string $base): array
    {
        return array_values(array_filter(self::allowedFor($base), fn (string $key) => ! self::isFixedByBase($key)));
    }

    /**
     * What a role on $base stores for the requested $keys: the grantable ones plus the base's
     * fixed keys, unique and sorted. Keys outside allowedFor($base) must be refused before this.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function toStore(string $base, array $keys): array
    {
        $stored = array_values(array_unique(array_merge(
            array_values(array_intersect($keys, self::grantableFor($base))),
            self::fixedFor($base),
        )));
        sort($stored);

        return $stored;
    }

    /**
     * The keys a role shows in role payloads: the built-in Administrator every key; otherwise its
     * stored grantable keys plus its base's fixed keys, in catalogue order.
     *
     * @return list<string>
     */
    public static function shownFor(Role $role): array
    {
        if ($role->is_builtin && $role->base_role === 'admin') {
            return self::allowedFor('admin');
        }

        $stored = is_array($role->permissions) ? $role->permissions : [];
        $keys = array_merge(array_intersect($stored, self::grantableFor($role->base_role)), self::fixedFor($role->base_role));

        return array_values(array_intersect(self::keys(), $keys));
    }

    /** @return list<array{key: string, label: string, group: string, allowed_bases: list<string>, fixed_by_base: bool}> */
    public static function catalogue(): array
    {
        $out = [];
        foreach (self::ALL as $key => $def) {
            $out[] = [
                'key' => $key,
                'label' => $def['label'],
                'group' => $def['group'],
                'allowed_bases' => $def['allowed_bases'],
                'fixed_by_base' => self::isFixedByBase($key),
            ];
        }

        return $out;
    }

    /** @return list<string> the keys $user holds, in catalogue order */
    public static function for(User $user): array
    {
        return self::resolved($user)['keys'];
    }

    /** The user's role (role_id), or null for the super admin. */
    public static function roleOf(User $user): ?Role
    {
        return self::resolved($user)['role'];
    }

    public static function has(User $user, string $key): bool
    {
        if (! array_key_exists($key, self::ALL)) {
            throw new InvalidArgumentException("Unknown permission: {$key}");
        }

        return in_array($key, self::for($user), true);
    }

    /**
     * The no-escalation rule: true when $actor holds every key in $keys. A user may only create,
     * change or assign a role to someone whose permissions (current and resulting) they hold.
     *
     * @param  list<string>  $keys
     */
    public static function covers(User $actor, array $keys): bool
    {
        return self::missing($actor, $keys) === [];
    }

    /**
     * The keys of $keys that $actor does not hold, in the given order.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function missing(User $actor, array $keys): array
    {
        return array_values(array_diff($keys, self::for($actor)));
    }

    /**
     * The keys a user on $role (of base $base) holds: a built-in Administrator every key, otherwise
     * the role's stored keys that $base may hold. Task 4 reuses it for a chosen role_id.
     *
     * @return list<string>
     */
    public static function forRole(Role $role, string $base): array
    {
        if ($role->is_builtin && $role->base_role === 'admin') {
            return self::allowedFor('admin');
        }

        $stored = is_array($role->permissions) ? $role->permissions : [];

        return array_values(array_intersect(self::allowedFor($base), $stored));
    }

    /**
     * The keys a user of base role $base would hold on the business's built-in role for that base
     * (what a user created or changed through the base `role` field gets).
     *
     * @return list<string>
     */
    public static function forBuiltinBase(int $businessId, string $base): array
    {
        $role = BusinessContext::run($businessId, fn () => Role::withoutGlobalScopes()
            ->where('business_id', $businessId)->where('base_role', $base)->where('is_builtin', true)->first());

        return $role === null ? (self::DEFAULTS[$base] ?? []) : self::forRole($role, $base);
    }

    /** Drops the memoised permissions (of $user only, or of every user when null). */
    public static function forget(?User $user = null): void
    {
        $request = request();
        if ($user === null) {
            $request->attributes->remove(self::ATTRIBUTE);

            return;
        }

        $cached = $request->attributes->get(self::ATTRIBUTE);
        if (is_array($cached)) {
            unset($cached[$user->id]);
            $request->attributes->set(self::ATTRIBUTE, $cached);
        }
    }

    public static function deniedResponse(string $key): JsonResponse
    {
        return response()->json([
            'code' => 'permission_denied',
            'permission' => $key,
            'message' => self::DENIED_MESSAGE,
        ], 403);
    }

    /** @return array{role: ?Role, keys: list<string>} */
    private static function resolved(User $user): array
    {
        if ($user->isSuperAdmin() || $user->business_id === null) {
            return ['role' => null, 'keys' => self::keys()];
        }

        $request = request();
        $memo = $request->route() !== null;
        if ($memo) {
            $cached = $request->attributes->get(self::ATTRIBUTE);
            if (is_array($cached) && isset($cached[$user->id])) {
                return $cached[$user->id];
            }
        }

        $resolved = self::resolve($user);

        if ($memo) {
            $cached = $request->attributes->get(self::ATTRIBUTE);
            $cached = is_array($cached) ? $cached : [];
            $cached[$user->id] = $resolved;
            $request->attributes->set(self::ATTRIBUTE, $cached);
        }

        return $resolved;
    }

    /** @return array{role: ?Role, keys: list<string>} */
    private static function resolve(User $user): array
    {
        $base = (string) $user->role;

        // Read in the user's own business: the caller may be a platform request (impersonation)
        // whose RLS context cannot see the business's roles.
        // A model saved without role_id has it filled by the users_resolve_role trigger: read it back.
        $role = BusinessContext::run((int) $user->business_id, function () use ($user) {
            $roleId = $user->role_id ?? ($user->exists ? User::withoutGlobalScopes()->whereKey($user->id)->value('role_id') : null);

            return $roleId === null ? null
                : Role::withoutGlobalScopes()->where('business_id', $user->business_id)->find($roleId);
        });

        if ($role === null) {
            // Every business user has a role (DB CHECK); fall back to what the base role does today.
            return ['role' => null, 'keys' => self::DEFAULTS[$base] ?? []];
        }

        return ['role' => $role, 'keys' => self::forRole($role, $base)];
    }
}
