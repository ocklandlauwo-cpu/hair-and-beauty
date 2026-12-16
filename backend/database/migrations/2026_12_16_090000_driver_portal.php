<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle V7, driver portal:
 * - drivers gains the portal PIN (bcrypt hash; null = portal off), failed attempts / lock and last login.
 * - driver_portal_tokens: hashed bearer tokens of signed-in drivers. A platform table (no RLS, like
 *   personal_access_tokens): the token is looked up before any business context exists; every row
 *   carries business_id and a composite FK to its driver.
 * - rent_suspensions.requested_by_driver_id and vehicle_incidents.reported_by_driver_id: requests sent
 *   from the portal.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne('SELECT to_regclass(?) AS r', ['public.driver_portal_tokens'])->r !== null) {
                throw new RuntimeException('Driver portal migration (up) stopped before any change. driver_portal_tokens already exists.');
            }

            $db->statement('
                ALTER TABLE drivers
                    ADD COLUMN portal_pin_hash varchar(255) NULL,
                    ADD COLUMN portal_pin_set_at timestamp(0) without time zone NULL,
                    ADD COLUMN portal_failed_attempts smallint NOT NULL DEFAULT 0,
                    ADD COLUMN portal_locked_until timestamp(0) without time zone NULL,
                    ADD COLUMN portal_last_login_at timestamp(0) without time zone NULL
            ');

            $db->statement('
                CREATE TABLE driver_portal_tokens (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL,
                    driver_id bigint NOT NULL,
                    token_hash char(64) NOT NULL,
                    expires_at timestamp(0) without time zone NOT NULL,
                    last_used_at timestamp(0) without time zone NULL,
                    created_at timestamp(0) without time zone NULL,
                    CONSTRAINT driver_portal_tokens_token_hash_unique UNIQUE (token_hash),
                    CONSTRAINT driver_portal_tokens_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT driver_portal_tokens_driver_foreign FOREIGN KEY (driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE CASCADE
                )
            ');
            $db->statement('CREATE INDEX driver_portal_tokens_driver_index ON driver_portal_tokens (driver_id)');
            $db->statement('CREATE INDEX driver_portal_tokens_business_index ON driver_portal_tokens (business_id)');
            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON driver_portal_tokens TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE driver_portal_tokens_id_seq TO {$role}");

            $db->statement('ALTER TABLE rent_suspensions ADD COLUMN requested_by_driver_id bigint NULL');
            $db->statement('ALTER TABLE rent_suspensions ADD CONSTRAINT rent_suspensions_requested_by_driver_foreign
                FOREIGN KEY (requested_by_driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE SET NULL (requested_by_driver_id)');
            $db->statement('CREATE INDEX rent_suspensions_requested_by_driver_index ON rent_suspensions (requested_by_driver_id)');

            $db->statement('ALTER TABLE vehicle_incidents ADD COLUMN reported_by_driver_id bigint NULL');
            $db->statement('ALTER TABLE vehicle_incidents ADD CONSTRAINT vehicle_incidents_reported_by_driver_foreign
                FOREIGN KEY (reported_by_driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE SET NULL (reported_by_driver_id)');
            $db->statement('CREATE INDEX vehicle_incidents_reported_by_driver_index ON vehicle_incidents (reported_by_driver_id)');
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            foreach (['rent_suspensions' => 'requested_by_driver_id', 'vehicle_incidents' => 'reported_by_driver_id'] as $table => $col) {
                $db->statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
                $n = $db->table($table)->whereNotNull($col)->count();
                $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                if ($n > 0) {
                    throw new RuntimeException("Driver portal migration (down) stopped before any change. {$n} {$table} row(s) came from the portal.");
                }
            }
            $db->statement('ALTER TABLE vehicle_incidents DROP COLUMN reported_by_driver_id');
            $db->statement('ALTER TABLE rent_suspensions DROP COLUMN requested_by_driver_id');
            $db->statement('DROP TABLE driver_portal_tokens');
            $db->statement('ALTER TABLE drivers DROP COLUMN portal_pin_hash, DROP COLUMN portal_pin_set_at,
                DROP COLUMN portal_failed_attempts, DROP COLUMN portal_locked_until, DROP COLUMN portal_last_login_at');
        });
    }
};
