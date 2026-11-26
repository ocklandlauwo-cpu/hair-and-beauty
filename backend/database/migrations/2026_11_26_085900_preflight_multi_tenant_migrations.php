<?php

use App\Support\Tenancy\MultiTenantMigrationChecks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Runs before every 2026_11_26 multi-tenant migration and changes nothing.
 *
 * Laravel commits each migration separately. Without this, a late abort (duplicate phones in
 * 090200, duplicate emails in 090240, an unexpected FK in 090150/090210/090220) would leave
 * production with 090100's RLS already committed and the old app unable to work. Here every
 * abort condition is checked first, and all problems are reported in one message.
 *
 * Only the checks of migrations that have not run yet are evaluated, so this is a no-op on a
 * database that already has them (e.g. the dev DB, which applied them before this file existed).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $table = config('database.migrations.table', 'migrations');
        $table = is_array($table) ? $table['table'] : $table;

        MultiTenantMigrationChecks::assertPreflight($db, $db->table($table)->pluck('migration')->all());
    }

    public function down(): void
    {
        // Nothing to undo.
    }
};
