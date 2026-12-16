<?php

use Illuminate\Support\Facades\DB;

/**
 * Public tables that are NOT business-scoped. Every other table must carry business_id
 * and the business_isolation policy, and its FKs to other tenant tables must include business_id.
 */
function nonTenantTables(): array
{
    return [
        'businesses', 'users', 'migrations', 'jobs', 'job_batches', 'failed_jobs',
        'cache', 'cache_locks', 'sessions', 'password_reset_tokens', 'personal_access_tokens',
        'permissions', 'spatie_roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions',
        'plans', 'subscription_entries', 'impersonation_logs',
        // V7: looked up by token hash before any business context exists; rows carry business_id.
        'driver_portal_tokens',
    ];
}

function tenantTables(): array
{
    return collect(DB::connection('pgsql_owner')->select("
        SELECT table_name FROM information_schema.tables
        WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
        ORDER BY table_name
    "))->pluck('table_name')->reject(fn ($t) => in_array($t, nonTenantTables(), true))->values()->all();
}

test('every public table is either allowlisted or tenant-scoped', function () {
    $tables = tenantTables();
    expect($tables)->not->toBeEmpty();

    foreach ($tables as $table) {
        $column = DB::connection('pgsql_owner')->selectOne("
            SELECT is_nullable FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = ? AND column_name = 'business_id'
        ", [$table]);

        expect($column)->not->toBeNull("Table [{$table}] is not allowlisted and has no business_id column");
        expect($column->is_nullable)->toBe('NO', "Table [{$table}] has a nullable business_id column");

        $rls = DB::connection('pgsql_owner')->selectOne('
            SELECT relrowsecurity, relforcerowsecurity FROM pg_class
            WHERE oid = ?::regclass
        ', ["public.{$table}"]);

        expect($rls->relrowsecurity)->toBeTrue("Table [{$table}] does not have row level security enabled");
        expect($rls->relforcerowsecurity)->toBeTrue("Table [{$table}] does not FORCE row level security");

        $policy = DB::connection('pgsql_owner')->selectOne("
            SELECT permissive, cmd FROM pg_policies
            WHERE schemaname = 'public' AND tablename = ? AND policyname = 'business_isolation'
        ", [$table]);

        expect($policy)->not->toBeNull("Table [{$table}] has no business_isolation policy");
        expect($policy->permissive)->toBe('RESTRICTIVE', "Table [{$table}] business_isolation policy is not RESTRICTIVE");
        expect($policy->cmd)->toBe('ALL', "Table [{$table}] business_isolation policy does not cover ALL commands");
    }
});

test('every foreign key from a tenant table to a tenant table or users includes business_id', function () {
    $tables = tenantTables();
    $list = "'".implode("','", $tables)."'";
    // users is not RLS-scoped, but a tenant row must still only reference a user of its own business.
    $parents = "'".implode("','", [...$tables, 'users'])."'";

    $fks = DB::connection('pgsql_owner')->select("
        SELECT c.conname, c.conrelid::regclass::text AS child, c.confrelid::regclass::text AS parent,
            ARRAY(SELECT attname FROM pg_attribute WHERE attrelid = c.conrelid AND attnum = ANY (c.conkey))::text[] AS child_cols,
            ARRAY(SELECT attname FROM pg_attribute WHERE attrelid = c.confrelid AND attnum = ANY (c.confkey))::text[] AS parent_cols
        FROM pg_constraint c
        WHERE c.contype = 'f'
          AND c.connamespace = 'public'::regnamespace
          AND c.conrelid::regclass::text IN ({$list})
          AND c.confrelid::regclass::text IN ({$parents})
    ");

    expect($fks)->not->toBeEmpty();
    expect(collect($fks)->where('parent', 'users'))->not->toBeEmpty();

    foreach ($fks as $fk) {
        expect(str_contains($fk->child_cols, 'business_id') && str_contains($fk->parent_cols, 'business_id'))
            ->toBeTrue("FK [{$fk->conname}] {$fk->child} -> {$fk->parent} does not include business_id on both sides");
    }
});

test('every foreign key from users to a tenant table includes business_id', function () {
    $list = "'".implode("','", tenantTables())."'";

    $fks = DB::connection('pgsql_owner')->select("
        SELECT c.conname, c.confrelid::regclass::text AS parent,
            ARRAY(SELECT attname FROM pg_attribute WHERE attrelid = c.conrelid AND attnum = ANY (c.conkey))::text[] AS child_cols,
            ARRAY(SELECT attname FROM pg_attribute WHERE attrelid = c.confrelid AND attnum = ANY (c.confkey))::text[] AS parent_cols
        FROM pg_constraint c
        WHERE c.contype = 'f'
          AND c.conrelid = 'public.users'::regclass
          AND c.confrelid::regclass::text IN ({$list})
    ");

    expect($fks)->not->toBeEmpty();

    foreach ($fks as $fk) {
        expect(str_contains($fk->child_cols, 'business_id') && str_contains($fk->parent_cols, 'business_id'))
            ->toBeTrue("FK [{$fk->conname}] users -> {$fk->parent} does not include business_id on both sides");
    }
});
