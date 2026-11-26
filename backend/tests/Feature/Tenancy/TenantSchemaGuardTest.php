<?php

use Illuminate\Support\Facades\DB;

/**
 * Tables that are deliberately NOT scoped to a business.
 * Any new table must either be added here (with a reason) or get
 * business_id + the business_isolation policy.
 */
const NON_TENANT_TABLES = [
    'businesses', 'users', 'migrations', 'jobs', 'job_batches', 'failed_jobs',
    'cache', 'cache_locks', 'sessions', 'password_reset_tokens', 'personal_access_tokens',
    'permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions',
];

test('every public table is either allowlisted or tenant-scoped', function () {
    $tables = collect(DB::connection('pgsql_owner')->select("
        SELECT table_name FROM information_schema.tables
        WHERE table_schema = 'public' AND table_type = 'BASE TABLE'
        ORDER BY table_name
    "))->pluck('table_name')->reject(fn ($t) => in_array($t, NON_TENANT_TABLES, true));

    expect($tables)->not->toBeEmpty();

    foreach ($tables as $table) {
        $column = DB::connection('pgsql_owner')->selectOne("
            SELECT is_nullable FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name = ? AND column_name = 'business_id'
        ", [$table]);

        expect($column)->not->toBeNull("Table [{$table}] is not allowlisted and has no business_id column");
        expect($column->is_nullable)->toBe('NO', "Table [{$table}] has a nullable business_id column");

        $policy = DB::connection('pgsql_owner')->selectOne("
            SELECT permissive FROM pg_policies
            WHERE schemaname = 'public' AND tablename = ? AND policyname = 'business_isolation'
        ", [$table]);

        expect($policy)->not->toBeNull("Table [{$table}] has no business_isolation policy");
        expect($policy->permissive)->toBe('RESTRICTIVE', "Table [{$table}] business_isolation policy is not RESTRICTIVE");
    }
});
