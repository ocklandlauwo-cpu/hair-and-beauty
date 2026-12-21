<?php

namespace App\Support;

use App\Models\Business;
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
 * (users.role, what RLS reads) and of their business's type. The super admin holds every key, as the
 * plan gates let them through.
 *
 * Business types (Business::TYPES): every key is tagged with the types it belongs to (`types`).
 * A business only ever holds, sees and grants the keys of its own type (keysForType): Fleet keys are
 * vehicle-only, the retail keys retail-only, and users/roles/settings are shared. A vehicle business
 * has admin-based roles only (BASES_BY_TYPE).
 *
 * Memoised in the request attribute `user_permissions` (per user id) only while an HTTP request is
 * being handled (the request has a route); console code and jobs always read fresh. Writers of a
 * role or of a user's role call forget().
 */
final class Permissions
{
    public const ATTRIBUTE = 'user_permissions';

    public const GROUPS = ['Sales', 'Purchases', 'Stock', 'Products', 'Customers', 'Money', 'Reports', 'People', 'Business', 'Fleet', 'Rent'];

    private const ADMIN_ONLY = ['admin'];

    private const ADMIN_KEEPER = ['admin', 'store_keeper'];

    private const ADMIN_SELLER = ['admin', 'seller'];

    private const ANY_BASE = ['admin', 'store_keeper', 'seller'];

    /** The retail engine's keys apply to retail and stationery businesses. */
    private const RETAIL = ['retail', 'stationery'];

    private const VEHICLE = ['vehicle'];

    private const STATIONERY = ['stationery'];

    private const ALL_TYPES = ['retail', 'vehicle', 'stationery'];

    /**
     * fixed_by_base: the key is decided by the base role (pure data scope: RLS and the base role
     * decide), not by the role. It can't be granted or removed in a role: role writes ignore it and
     * store it iff it is in DEFAULTS[base]; role payloads show it the same way.
     *
     * @var array<string, array{label: string, group: string, allowed_bases: list<string>, types: list<string>, fixed_by_base?: true}>
     */
    public const ALL = [
        'sales.record' => ['label' => 'Record sales', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'sales.discount' => ['label' => 'Give a discount on a sale', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'sales.price_override' => ['label' => 'Change the price on a sale', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'sales.revert' => ['label' => 'Revert sales', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'sales.view_all' => ['label' => 'View the sales of every shop', 'group' => 'Sales', 'allowed_bases' => self::ADMIN_KEEPER, 'fixed_by_base' => true, 'types' => self::RETAIL],

        'purchases.view' => ['label' => 'View purchases', 'group' => 'Purchases', 'allowed_bases' => self::ADMIN_KEEPER, 'types' => self::RETAIL],
        'purchases.record' => ['label' => 'Record purchases', 'group' => 'Purchases', 'allowed_bases' => self::ADMIN_KEEPER, 'types' => self::RETAIL],
        'purchases.correct' => ['label' => 'Correct or delete purchases', 'group' => 'Purchases', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'suppliers.manage' => ['label' => 'Add, edit and delete suppliers', 'group' => 'Purchases', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],

        'stock.view' => ['label' => 'View stock', 'group' => 'Stock', 'allowed_bases' => self::ANY_BASE, 'fixed_by_base' => true, 'types' => self::RETAIL],
        'stock.adjust' => ['label' => 'Adjust stock counts', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'distributions.create' => ['label' => 'Send stock to shops', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_KEEPER, 'types' => self::RETAIL],
        'distributions.confirm' => ['label' => 'Confirm stock received at the shop', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'distributions.revert' => ['label' => 'Revert or cancel distributions', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_KEEPER, 'types' => self::RETAIL],

        'products.manage' => ['label' => 'Add, edit and delete products', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'products.set_prices' => ['label' => 'Set product prices', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'batches.manage' => ['label' => 'Add product batches', 'group' => 'Products', 'allowed_bases' => self::ADMIN_KEEPER, 'types' => self::RETAIL],
        'categories.manage' => ['label' => 'Manage categories', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'providers.manage' => ['label' => 'Manage service providers', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],

        'clients.create' => ['label' => 'Add clients', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'clients.manage' => ['label' => 'Edit and delete clients', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'sms.send' => ['label' => 'Send SMS to customers', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],

        'expenses.record' => ['label' => 'Record expenses', 'group' => 'Money', 'allowed_bases' => self::ANY_BASE, 'types' => self::RETAIL],
        'expenses.view_all' => ['label' => 'View the expenses of every shop', 'group' => 'Money', 'allowed_bases' => self::ADMIN_KEEPER, 'fixed_by_base' => true, 'types' => self::RETAIL],
        'reconciliations.submit' => ['label' => 'Submit the daily reconciliation', 'group' => 'Money', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'reconciliations.verify' => ['label' => 'Verify reconciliations', 'group' => 'Money', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'bank.manage' => ['label' => 'Bank deposits and withdrawals', 'group' => 'Money', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],

        'reports.pnl' => ['label' => 'View profit and loss', 'group' => 'Reports', 'allowed_bases' => self::ANY_BASE, 'types' => self::RETAIL],
        'reports.sales' => ['label' => 'View the sales report', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'reports.download' => ['label' => 'Download weekly and monthly reports', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_KEEPER, 'types' => self::RETAIL],
        'reports.insights' => ['label' => 'View AI reports and charts', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'dashboard.business' => ['label' => 'View the business dashboard', 'group' => 'Reports', 'allowed_bases' => self::ADMIN_ONLY, 'fixed_by_base' => true, 'types' => self::RETAIL],

        'users.manage' => ['label' => 'Manage users', 'group' => 'People', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::ALL_TYPES],
        'roles.manage' => ['label' => 'Manage roles', 'group' => 'People', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::ALL_TYPES],
        'attendance.clock' => ['label' => 'Clock in and out', 'group' => 'People', 'allowed_bases' => self::ANY_BASE, 'types' => self::RETAIL],
        'attendance.view_all' => ['label' => "View everyone's attendance", 'group' => 'People', 'allowed_bases' => self::ADMIN_KEEPER, 'types' => self::RETAIL],

        'settings.manage' => ['label' => 'Manage business settings, shops and subscription', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::ALL_TYPES],
        'news.manage' => ['label' => 'Publish news', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'saloon.record' => ['label' => 'Record saloon sales', 'group' => 'Business', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::RETAIL],
        'saloon.manage' => ['label' => 'Manage saloon services and tools', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::RETAIL],
        'services.manage' => ['label' => 'Manage services, their prices and materials', 'group' => 'Products', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::STATIONERY],
        'equipment.manage' => ['label' => 'Manage equipment and its maintenance', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::STATIONERY],
        'counters.record' => ['label' => 'Record machine counter readings', 'group' => 'Business', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::STATIONERY],
        'counters.review' => ['label' => 'Review machine counter discrepancies', 'group' => 'Business', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::STATIONERY],
        'wastage.record' => ['label' => 'Record wastage', 'group' => 'Stock', 'allowed_bases' => self::ANY_BASE, 'types' => self::STATIONERY],
        'wastage.approve' => ['label' => 'Approve, reject and reverse wastage', 'group' => 'Stock', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::STATIONERY],
        'orders.manage' => ['label' => 'Take and progress customer orders, and take their payments', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_SELLER, 'types' => self::STATIONERY],
        'orders.cancel' => ['label' => 'Cancel customer orders, refund and void payments', 'group' => 'Customers', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::STATIONERY],

        'fleet.view' => ['label' => 'View vehicles, drivers and assignments', 'group' => 'Fleet', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'fleet.manage' => ['label' => 'Add and edit vehicles and vehicle types', 'group' => 'Fleet', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'drivers.manage' => ['label' => 'Add and edit drivers and guarantors', 'group' => 'Fleet', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'assignments.manage' => ['label' => 'Assign drivers to vehicles', 'group' => 'Fleet', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'fleet.expenses' => ['label' => 'Record and void vehicle expenses', 'group' => 'Fleet', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'fleet.incidents' => ['label' => 'Record and resolve vehicle incidents', 'group' => 'Fleet', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],

        'rent.view' => ['label' => 'View rent, payments and arrears', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'rent.manage' => ['label' => 'Set, change and correct rent agreements', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'payments.record' => ['label' => 'Record rent payments', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'payments.approve' => ['label' => 'Approve or reject rent payments', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'payments.void' => ['label' => 'Void rent payments', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'suspensions.approve' => ['label' => 'Approve or reject rent suspensions', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'rent.reconcile' => ['label' => 'Close and reopen rent reconciliations', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
        'contracts.approve' => ['label' => 'Approve signed rental contracts', 'group' => 'Rent', 'allowed_bases' => self::ADMIN_ONLY, 'types' => self::VEHICLE],
    ];

    /** @var array<string, list<string>> base role → keys it holds today (catalogue order) */
    public const DEFAULTS = [
        'admin' => [
            'sales.record', 'sales.discount', 'sales.price_override', 'sales.revert', 'sales.view_all',
            'purchases.view', 'purchases.record', 'purchases.correct', 'suppliers.manage',
            'stock.view', 'stock.adjust', 'distributions.create', 'distributions.confirm', 'distributions.revert',
            'products.manage', 'products.set_prices', 'batches.manage', 'categories.manage', 'providers.manage',
            'clients.create', 'clients.manage', 'sms.send',
            'expenses.record', 'expenses.view_all', 'reconciliations.submit', 'reconciliations.verify', 'bank.manage',
            'reports.pnl', 'reports.sales', 'reports.download', 'reports.insights', 'dashboard.business',
            'users.manage', 'roles.manage', 'attendance.clock', 'attendance.view_all',
            'settings.manage', 'news.manage', 'saloon.record', 'saloon.manage', 'services.manage', 'equipment.manage', 'counters.record', 'counters.review', 'wastage.record', 'wastage.approve', 'orders.manage', 'orders.cancel',
            'fleet.view', 'fleet.manage', 'drivers.manage', 'assignments.manage', 'fleet.expenses', 'fleet.incidents',
            'rent.view', 'rent.manage', 'payments.record', 'payments.approve', 'payments.void', 'suspensions.approve', 'rent.reconcile',
            'contracts.approve',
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

    /** Extra default keys by business type and base role, on top of DEFAULTS (stationery sellers record counter readings). */
    public const TYPE_DEFAULTS = [
        'stationery' => ['seller' => ['counters.record', 'wastage.record', 'orders.manage'], 'store_keeper' => ['wastage.record']],
    ];

    /** @return list<string> the defaults of a built-in role on $base in a business of $type */
    public static function defaultsFor(string $base, string $type): array
    {
        return self::ofType(array_values(array_unique([...self::DEFAULTS[$base] ?? [], ...self::TYPE_DEFAULTS[$type][$base] ?? []])), $type);
    }

    /** business type → the base roles its roles and users may have */
    public const BASES_BY_TYPE = [
        'retail' => ['admin', 'store_keeper', 'seller'],
        'stationery' => ['admin', 'store_keeper', 'seller'],
        'vehicle' => ['admin'],
    ];

    public const DENIED_MESSAGE = "You don't have permission to do this.";

    /** @return list<string> every key, in catalogue order */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return list<string> the keys of business type $type, in catalogue order */
    public static function keysForType(string $type): array
    {
        return array_keys(array_filter(self::ALL, fn (array $def) => in_array($type, $def['types'], true)));
    }

    /** @return list<string> the groups holding keys of business type $type, in GROUPS order */
    public static function groupsForType(string $type): array
    {
        $groups = array_unique(array_map(fn (string $key) => self::ALL[$key]['group'], self::keysForType($type)));

        return array_values(array_intersect(self::GROUPS, $groups));
    }

    /** @return list<string> the base roles a business of type $type may use */
    public static function basesForType(string $type): array
    {
        return self::BASES_BY_TYPE[$type] ?? [];
    }

    /** The type of business $businessId ('retail' when unknown: existing businesses are retail). */
    public static function businessType(?int $businessId): string
    {
        if ($businessId === null) {
            return 'retail';
        }

        return Business::withoutGlobalScopes()->whereKey($businessId)->value('business_type') ?? 'retail';
    }

    /**
     * $keys narrowed to business type $type (order kept); every key when $type is null.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function ofType(array $keys, ?string $type): array
    {
        return $type === null ? $keys : array_values(array_intersect($keys, self::keysForType($type)));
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

    /** @return list<string> the fixed_by_base keys a role on $base holds (those in DEFAULTS[$base]), of $type when given */
    public static function fixedFor(string $base, ?string $type = null): array
    {
        return self::ofType(array_values(array_filter(self::DEFAULTS[$base] ?? [], fn (string $key) => self::isFixedByBase($key))), $type);
    }

    /** @return list<string> the keys a role on $base may be given or refused (allowed and not fixed_by_base), of $type when given */
    public static function grantableFor(string $base, ?string $type = null): array
    {
        return self::ofType(array_values(array_filter(self::allowedFor($base), fn (string $key) => ! self::isFixedByBase($key))), $type);
    }

    /**
     * What a role on $base stores for the requested $keys: the grantable ones plus the base's
     * fixed keys (of business type $type when given), unique and sorted. Keys outside
     * allowedFor($base) or of another type must be refused before this.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function toStore(string $base, array $keys, ?string $type = null): array
    {
        $stored = array_values(array_unique(array_merge(
            array_values(array_intersect($keys, self::grantableFor($base, $type))),
            self::fixedFor($base, $type),
        )));
        sort($stored);

        return $stored;
    }

    /**
     * The keys a role shows in role payloads: the built-in Administrator every key; otherwise its
     * stored grantable keys plus its base's fixed keys, in catalogue order. Only keys of the role's
     * business type.
     *
     * @return list<string>
     */
    public static function shownFor(Role $role): array
    {
        $type = self::businessType($role->business_id === null ? null : (int) $role->business_id);

        if ($role->is_builtin && $role->base_role === 'admin') {
            return self::ofType(self::allowedFor('admin'), $type);
        }

        $stored = is_array($role->permissions) ? $role->permissions : [];
        $keys = array_merge(array_intersect($stored, self::grantableFor($role->base_role)), self::fixedFor($role->base_role));

        return self::ofType(array_values(array_intersect(self::keys(), $keys)), $type);
    }

    /**
     * The catalogue, of business type $type when given (every key otherwise).
     *
     * @return list<array{key: string, label: string, group: string, allowed_bases: list<string>, fixed_by_base: bool}>
     */
    public static function catalogue(?string $type = null): array
    {
        $out = [];
        foreach (self::ALL as $key => $def) {
            if ($type !== null && ! in_array($type, $def['types'], true)) {
                continue;
            }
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
     * the role's stored keys that $base may hold; only keys of the role's business type. Task 4
     * reuses it for a chosen role_id.
     *
     * @return list<string>
     */
    public static function forRole(Role $role, string $base): array
    {
        $type = self::businessType($role->business_id === null ? null : (int) $role->business_id);

        if ($role->is_builtin && $role->base_role === 'admin') {
            return self::ofType(self::allowedFor('admin'), $type);
        }

        $stored = is_array($role->permissions) ? $role->permissions : [];

        return self::ofType(array_values(array_intersect(self::allowedFor($base), $stored)), $type);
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

        return $role === null
            ? self::defaultsFor($base, self::businessType($businessId))
            : self::forRole($role, $base);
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
            return ['role' => null, 'keys' => self::defaultsFor($base, self::businessType((int) $user->business_id))];
        }

        return ['role' => $role, 'keys' => self::forRole($role, $base)];
    }
}
