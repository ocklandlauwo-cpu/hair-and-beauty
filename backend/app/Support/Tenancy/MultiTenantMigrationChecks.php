<?php

namespace App\Support\Tenancy;

use App\Support\PhoneNumber;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Every condition that can make a 2026_11_26 multi-tenant migration abort, in one place.
 *
 * Laravel commits each migration on its own, so an abort in a late migration (e.g. duplicate
 * phones in 090200) would leave production with RLS already live (090100) and the old app
 * unable to work. The preflight migration (2026_11_26_085900) therefore runs all of these
 * checks before anything changes, and each migration still runs its own check through the
 * same methods, so the two can never disagree.
 *
 * All methods are read-only.
 */
final class MultiTenantMigrationChecks
{
    public const TENANT_TABLES = [
        'locations', 'categories', 'products', 'batches', 'purchases', 'purchase_items',
        'stock_movements', 'distributions', 'distribution_items', 'clients', 'sales',
        'sale_items', 'reconciliations', 'expenses', 'attendance', 'news', 'asked_products',
        'providers', 'saloon_services', 'saloon_sales', 'saloon_tools', 'bank_deposits',
        'bank_withdrawals',
    ];

    /** Migrations whose abort conditions the preflight checks, keyed by check. */
    public const MIGRATIONS = [
        'uniques' => '2026_11_26_090100_add_business_id_to_tenant_tables',
        'tenant_fks' => '2026_11_26_090150_add_composite_tenant_foreign_keys',
        'users' => '2026_11_26_090200_add_tenancy_columns_to_users',
        'user_fks' => '2026_11_26_090210_add_composite_user_foreign_keys',
        'user_location_fk' => '2026_11_26_090220_add_composite_user_location_foreign_key',
        'emails' => '2026_11_26_090240_normalize_user_emails',
    ];

    /** [table, column] single-column uniques that 090100 swaps for (business_id, column). */
    public const SWAPPED_UNIQUES = [
        ['categories', 'name'],
        ['products', 'sku'],
    ];

    /**
     * FKs between tenant tables (090150): [constraint, child table, child column, parent table, ON DELETE].
     * Discovered from pg_constraint on 2026-11-26. All originals have the form
     * "FOREIGN KEY (<col>) REFERENCES <parent>(id) ON DELETE <action>".
     */
    public const TENANT_FKS = [
        ['asked_products_location_id_foreign', 'asked_products', 'location_id', 'locations', 'RESTRICT'],
        ['attendance_location_id_foreign', 'attendance', 'location_id', 'locations', 'RESTRICT'],
        ['bank_deposits_location_id_foreign', 'bank_deposits', 'location_id', 'locations', 'RESTRICT'],
        ['batches_product_id_foreign', 'batches', 'product_id', 'products', 'CASCADE'],
        ['clients_location_id_foreign', 'clients', 'location_id', 'locations', 'RESTRICT'],
        ['distribution_items_batch_id_foreign', 'distribution_items', 'batch_id', 'batches', 'SET NULL'],
        ['distribution_items_distribution_id_foreign', 'distribution_items', 'distribution_id', 'distributions', 'CASCADE'],
        ['distribution_items_product_id_foreign', 'distribution_items', 'product_id', 'products', 'RESTRICT'],
        ['distributions_from_location_id_foreign', 'distributions', 'from_location_id', 'locations', 'RESTRICT'],
        ['distributions_to_location_id_foreign', 'distributions', 'to_location_id', 'locations', 'RESTRICT'],
        ['expenses_location_id_foreign', 'expenses', 'location_id', 'locations', 'RESTRICT'],
        ['products_category_id_foreign', 'products', 'category_id', 'categories', 'RESTRICT'],
        ['purchase_items_batch_id_foreign', 'purchase_items', 'batch_id', 'batches', 'SET NULL'],
        ['purchase_items_product_id_foreign', 'purchase_items', 'product_id', 'products', 'RESTRICT'],
        ['purchase_items_purchase_id_foreign', 'purchase_items', 'purchase_id', 'purchases', 'CASCADE'],
        ['reconciliations_location_id_foreign', 'reconciliations', 'location_id', 'locations', 'RESTRICT'],
        ['sale_items_batch_id_foreign', 'sale_items', 'batch_id', 'batches', 'SET NULL'],
        ['sale_items_product_id_foreign', 'sale_items', 'product_id', 'products', 'RESTRICT'],
        ['sale_items_sale_id_foreign', 'sale_items', 'sale_id', 'sales', 'CASCADE'],
        ['sales_client_id_foreign', 'sales', 'client_id', 'clients', 'SET NULL'],
        ['sales_location_id_foreign', 'sales', 'location_id', 'locations', 'RESTRICT'],
        ['saloon_sales_location_id_foreign', 'saloon_sales', 'location_id', 'locations', 'RESTRICT'],
        ['saloon_sales_product_id_foreign', 'saloon_sales', 'product_id', 'products', 'SET NULL'],
        ['saloon_sales_provider_id_foreign', 'saloon_sales', 'provider_id', 'providers', 'RESTRICT'],
        ['saloon_sales_saloon_service_id_foreign', 'saloon_sales', 'saloon_service_id', 'saloon_services', 'RESTRICT'],
        ['saloon_tools_location_id_foreign', 'saloon_tools', 'location_id', 'locations', 'RESTRICT'],
        ['stock_movements_batch_id_foreign', 'stock_movements', 'batch_id', 'batches', 'SET NULL'],
        ['stock_movements_location_id_foreign', 'stock_movements', 'location_id', 'locations', 'RESTRICT'],
        ['stock_movements_product_id_foreign', 'stock_movements', 'product_id', 'products', 'RESTRICT'],
    ];

    /**
     * FKs from tenant tables to users (090210): [constraint, child table, child column, ON DELETE].
     * All originals have the form "FOREIGN KEY (<col>) REFERENCES users(id) ON DELETE <action>".
     */
    public const USER_FKS = [
        ['asked_products_created_by_foreign', 'asked_products', 'created_by', 'RESTRICT'],
        ['attendance_user_id_foreign', 'attendance', 'user_id', 'RESTRICT'],
        ['bank_deposits_verified_by_foreign', 'bank_deposits', 'verified_by', 'RESTRICT'],
        ['bank_withdrawals_recorded_by_foreign', 'bank_withdrawals', 'recorded_by', 'RESTRICT'],
        ['distributions_confirmed_by_foreign', 'distributions', 'confirmed_by', 'SET NULL'],
        ['distributions_distributed_by_foreign', 'distributions', 'distributed_by', 'RESTRICT'],
        ['expenses_recorded_by_foreign', 'expenses', 'recorded_by', 'RESTRICT'],
        ['news_created_by_foreign', 'news', 'created_by', 'RESTRICT'],
        ['purchases_purchased_by_foreign', 'purchases', 'purchased_by', 'RESTRICT'],
        ['reconciliations_seller_id_foreign', 'reconciliations', 'seller_id', 'RESTRICT'],
        ['reconciliations_verified_by_foreign', 'reconciliations', 'verified_by', 'SET NULL'],
        ['sales_reverted_by_foreign', 'sales', 'reverted_by', 'SET NULL'],
        ['sales_sold_by_foreign', 'sales', 'sold_by', 'RESTRICT'],
        ['saloon_sales_created_by_foreign', 'saloon_sales', 'created_by', 'RESTRICT'],
        ['saloon_tools_recorded_by_foreign', 'saloon_tools', 'recorded_by', 'RESTRICT'],
        ['stock_movements_performed_by_foreign', 'stock_movements', 'performed_by', 'RESTRICT'],
    ];

    /** users.location_id FK (090220) as it is before that migration. */
    public const USER_LOCATION_FK = 'users_location_id_foreign';

    public const USER_LOCATION_FK_ORIGINAL = 'FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE SET NULL';

    // ── Preflight ─────────────────────────────────────────────────────────────

    /**
     * Problems that would abort any multi-tenant migration not yet in $ran (migration names
     * already recorded in the migrations table). Empty when every migration has run.
     *
     * @param  list<string>  $ran
     * @return list<string>
     */
    public static function preflightProblems(Connection $db, array $ran): array
    {
        $pending = fn (string $key): bool => ! in_array(self::MIGRATIONS[$key], $ran, true);
        $problems = [];

        if ($pending('users')) {
            $duplicates = self::duplicatePhones($db);
            if ($duplicates !== []) {
                $problems[] = self::duplicatePhonesMessage($duplicates);
            }

            $roleChecks = self::roleCheckNames($db);
            if (count($roleChecks) !== 1) {
                $problems[] = self::roleCheckMessage($roleChecks);
            }
        }

        if ($pending('emails')) {
            $duplicates = self::duplicateEmails($db);
            if ($duplicates !== []) {
                $problems[] = self::duplicateEmailsMessage($duplicates);
            }
        }

        if ($pending('uniques')) {
            foreach (self::SWAPPED_UNIQUES as [$table, $column]) {
                if (self::singleColumnUnique($db, $table, $column) === null) {
                    $problems[] = self::missingUniqueMessage($table, $column);
                }
            }
        }

        if ($pending('tenant_fks')) {
            $fk = self::tenantForeignKeyProblems($db);
            if ($fk !== []) {
                $problems[] = self::TENANT_FKS_HEADER."\n".implode("\n", $fk);
            }
        }

        if ($pending('user_fks')) {
            $fk = self::userForeignKeyProblems($db);
            if ($fk !== []) {
                $problems[] = self::USER_FKS_HEADER."\n".implode("\n", $fk);
            }
        }

        if ($pending('user_location_fk')) {
            $fk = self::userLocationForeignKeyProblem($db);
            if ($fk !== null) {
                $problems[] = $fk;
            }
        }

        return $problems;
    }

    /** @param list<string> $ran */
    public static function assertPreflight(Connection $db, array $ran): void
    {
        $problems = self::preflightProblems($db, $ran);

        if ($problems !== []) {
            throw new RuntimeException(
                "Multi-tenant migration preflight failed. Nothing has been changed. Fix the following and re-deploy:\n- "
                .implode("\n- ", $problems)
            );
        }
    }

    // ── Users: phones (090200) ────────────────────────────────────────────────

    /**
     * Users whose phones become equal after PhoneNumber::normalize. Computed in PHP, so it
     * works both before and after normalization (normalize is idempotent).
     *
     * @return array<string, list<string>> canonical phone => emails, both sorted
     */
    public static function duplicatePhones(Connection $db): array
    {
        $groups = [];
        foreach ($db->table('users')->whereNotNull('phone')->get(['email', 'phone']) as $user) {
            $normalized = PhoneNumber::normalize($user->phone);
            if ($normalized !== '') {
                $groups[$normalized][] = $user->email;
            }
        }

        $duplicates = array_filter($groups, fn ($emails) => count($emails) > 1);
        ksort($duplicates, SORT_STRING);

        return array_map(function ($emails) {
            sort($emails, SORT_STRING);

            return $emails;
        }, $duplicates);
    }

    /** @param array<string, list<string>> $duplicates */
    public static function duplicatePhonesMessage(array $duplicates): string
    {
        $list = collect($duplicates)->map(fn ($emails, $phone) => "{$phone}: ".implode(', ', $emails))->implode('; ');

        return "Duplicate phone numbers: {$list}. Give each user a distinct phone (or clear it) and re-run the migration.";
    }

    // ── Users: emails (090240) ────────────────────────────────────────────────

    /**
     * Users whose emails are equal ignoring case and surrounding spaces.
     *
     * @return array<string, list<string>> canonical email => stored emails
     */
    public static function duplicateEmails(Connection $db): array
    {
        return collect($db->select("
            SELECT lower(btrim(email)) AS canonical, string_agg(email, ', ' ORDER BY email COLLATE \"C\") AS emails
            FROM users
            GROUP BY lower(btrim(email))
            HAVING count(*) > 1
            ORDER BY lower(btrim(email))
        "))->mapWithKeys(fn ($row) => [$row->canonical => explode(', ', $row->emails)])->all();
    }

    /** @param array<string, list<string>> $duplicates */
    public static function duplicateEmailsMessage(array $duplicates): string
    {
        $list = collect($duplicates)->map(fn ($emails, $email) => "{$email}: ".implode(', ', $emails))->implode('; ');

        return "Duplicate emails (ignoring case): {$list}. Give each user a distinct email and re-run the migration.";
    }

    // ── Users: role CHECK (090200) ────────────────────────────────────────────

    /**
     * Laravel's enum() is a CHECK constraint on PostgreSQL. Find it by its definition
     * instead of trusting the conventional name.
     *
     * @return list<string>
     */
    public static function roleCheckNames(Connection $db): array
    {
        return collect($db->select("
            SELECT conname, pg_get_constraintdef(oid) AS def
            FROM pg_constraint
            WHERE conrelid = 'public.users'::regclass AND contype = 'c'
        "))->filter(fn ($c) => str_contains($c->def, '(role)') && str_contains($c->def, 'store_keeper'))
            ->pluck('conname')->values()->all();
    }

    /** @param list<string> $names */
    public static function roleCheckMessage(array $names): string
    {
        return 'Expected exactly one role CHECK constraint on users, found: '.implode(', ', $names);
    }

    public static function roleCheckName(Connection $db): string
    {
        $names = self::roleCheckNames($db);
        if (count($names) !== 1) {
            throw new RuntimeException(self::roleCheckMessage($names));
        }

        return $names[0];
    }

    // ── Tenant tables: uniques (090100) ───────────────────────────────────────

    public static function singleColumnUnique(Connection $db, string $table, string $column): ?string
    {
        $row = $db->selectOne("
            SELECT c.conname
            FROM pg_constraint c
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
            WHERE c.contype = 'u'
              AND c.conrelid = ?::regclass
              AND array_length(c.conkey, 1) = 1
              AND a.attname = ?
        ", ["public.{$table}", $column]);

        return $row?->conname;
    }

    public static function missingUniqueMessage(string $table, string $column): string
    {
        return "Expected a unique constraint on {$table}({$column}); none found.";
    }

    // ── Foreign keys (090150, 090210, 090220) ─────────────────────────────────

    public const TENANT_FKS_HEADER = 'Tenant foreign keys differ from what this migration expects:';

    public const USER_FKS_HEADER = 'Foreign keys to users differ from what this migration expects:';

    /** @return list<string> */
    public static function tenantForeignKeyProblems(Connection $db): array
    {
        $tenant = self::tenantList();

        return self::foreignKeyProblems($db, "
            SELECT conname, pg_get_constraintdef(oid) AS def
            FROM pg_constraint
            WHERE contype = 'f'
              AND connamespace = 'public'::regnamespace
              AND conrelid::regclass::text IN ({$tenant})
              AND confrelid::regclass::text IN ({$tenant})
        ", collect(self::TENANT_FKS)->mapWithKeys(fn ($fk) => [
            $fk[0] => "FOREIGN KEY ({$fk[2]}) REFERENCES {$fk[3]}(id) ON DELETE {$fk[4]}",
        ])->all());
    }

    /** @return list<string> */
    public static function userForeignKeyProblems(Connection $db): array
    {
        $tenant = self::tenantList();

        return self::foreignKeyProblems($db, "
            SELECT conname, pg_get_constraintdef(oid) AS def
            FROM pg_constraint
            WHERE contype = 'f'
              AND connamespace = 'public'::regnamespace
              AND conrelid::regclass::text IN ({$tenant})
              AND confrelid = 'public.users'::regclass
        ", collect(self::USER_FKS)->mapWithKeys(fn ($fk) => [
            $fk[0] => "FOREIGN KEY ({$fk[2]}) REFERENCES users(id) ON DELETE {$fk[3]}",
        ])->all());
    }

    /** Null when users has exactly the one expected FK to a tenant table. */
    public static function userLocationForeignKeyProblem(Connection $db): ?string
    {
        $live = collect($db->select("
            SELECT conname, pg_get_constraintdef(oid) AS def
            FROM pg_constraint
            WHERE contype = 'f'
              AND conrelid = 'public.users'::regclass
              -- to_regclass: the preflight runs before 090000 creates businesses.
              AND confrelid IS DISTINCT FROM to_regclass('public.businesses')
        "))->pluck('def', 'conname');

        if ($live->all() === [self::USER_LOCATION_FK => self::USER_LOCATION_FK_ORIGINAL]) {
            return null;
        }

        return 'Foreign keys from users differ from what this migration expects: '
            .$live->map(fn ($def, $name) => "{$name} [{$def}]")->implode('; ');
    }

    /** Throws with $header and the problem list, if any. */
    public static function assertNoProblems(array $problems, string $header): void
    {
        if ($problems !== []) {
            throw new RuntimeException($header."\n".implode("\n", $problems));
        }
    }

    /**
     * @param  array<string, string>  $expected  constraint name => definition
     * @return list<string>
     */
    private static function foreignKeyProblems(Connection $db, string $sql, array $expected): array
    {
        $live = collect($db->select($sql))->pluck('def', 'conname');

        $problems = [];
        foreach ($expected as $name => $def) {
            if (($live[$name] ?? null) !== $def) {
                $problems[] = "{$name}: expected [{$def}], found [".($live[$name] ?? 'missing').']';
            }
        }
        foreach ($live->keys()->diff(array_keys($expected)) as $extra) {
            $problems[] = "{$extra}: not in the migration's list [{$live[$extra]}]";
        }

        return $problems;
    }

    private static function tenantList(): string
    {
        return "'".implode("','", self::TENANT_TABLES)."'";
    }
}
