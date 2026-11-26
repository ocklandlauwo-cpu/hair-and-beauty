<?php

use App\Support\Platform\SubscriptionMigrationChecks as Checks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A super_admin user never has a location (Project 1 follow-up). Stops with the list of
 * offending super admins before changing anything (same check as the 090000 preflight).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $superAdmins = Checks::superAdminsWithLocation($db);
            if ($superAdmins !== []) {
                throw new RuntimeException('Super admins with a location (must be NULL): '.implode(', ', $superAdmins).'.');
            }

            $db->statement("ALTER TABLE users ADD CONSTRAINT users_super_admin_no_location_check CHECK (role <> 'super_admin' OR location_id IS NULL)");
        });
    }

    public function down(): void
    {
        DB::connection($this->connection)->statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_super_admin_no_location_check');
    }
};
