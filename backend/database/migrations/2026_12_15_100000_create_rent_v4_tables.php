<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle V4 tenant tables: rent_suspensions (dated, approved pauses of rent), rental_vehicle_changes
 * (a driver moved to another vehicle under the same agreement) and rent_reconciliations (closed
 * collection periods). Additive: no existing table changes.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private const TABLES = ['rent_suspensions', 'rental_vehicle_changes', 'rent_reconciliations'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->assertUpPreflight($db);

            $expr = self::CURRENT_BUSINESS;
            $user = fn (string $col, string $table) => "CONSTRAINT {$table}_{$col}_foreign FOREIGN KEY ({$col}, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL ({$col})";

            $db->statement("
                CREATE TABLE rent_suspensions (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    rental_agreement_id bigint NOT NULL,
                    reason varchar(20) NOT NULL,
                    starts_on date NOT NULL,
                    ends_on date NOT NULL,
                    notes text NULL,
                    status varchar(10) NOT NULL DEFAULT 'pending',
                    requested_by bigint NULL,
                    decided_by bigint NULL,
                    decided_at timestamp(0) without time zone NULL,
                    decision_note text NULL,
                    cancelled_by bigint NULL,
                    cancelled_at timestamp(0) without time zone NULL,
                    cancel_reason text NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT rent_suspensions_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rent_suspensions_reason_check CHECK (reason::text = ANY (ARRAY['illness'::text, 'accident'::text, 'breakdown'::text, 'other'::text])),
                    CONSTRAINT rent_suspensions_status_check CHECK (status::text = ANY (ARRAY['pending'::text, 'approved'::text, 'rejected'::text, 'cancelled'::text])),
                    CONSTRAINT rent_suspensions_dates_check CHECK (ends_on >= starts_on AND ends_on <= starts_on + 90),
                    CONSTRAINT rent_suspensions_decided_check CHECK ((status = 'pending') = (decided_at IS NULL)),
                    CONSTRAINT rent_suspensions_rejected_note_check CHECK (status <> 'rejected' OR decision_note IS NOT NULL),
                    CONSTRAINT rent_suspensions_cancelled_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL) AND (status = 'cancelled') = (cancel_reason IS NOT NULL)),
                    CONSTRAINT rent_suspensions_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT rent_suspensions_agreement_foreign FOREIGN KEY (rental_agreement_id, business_id) REFERENCES rental_agreements(id, business_id) ON DELETE RESTRICT,
                    {$user('requested_by', 'rent_suspensions')},
                    {$user('decided_by', 'rent_suspensions')},
                    {$user('cancelled_by', 'rent_suspensions')}
                )
            ");
            $db->statement('CREATE INDEX rent_suspensions_business_id_index ON rent_suspensions (business_id)');
            $db->statement('CREATE INDEX rent_suspensions_agreement_index ON rent_suspensions (rental_agreement_id)');
            $db->statement('CREATE INDEX rent_suspensions_business_status_index ON rent_suspensions (business_id, status)');
            foreach (['requested_by', 'decided_by', 'cancelled_by'] as $col) {
                $db->statement("CREATE INDEX rent_suspensions_{$col}_index ON rent_suspensions ({$col})");
            }

            $db->statement("
                CREATE TABLE rental_vehicle_changes (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    rental_agreement_id bigint NOT NULL,
                    from_assignment_id bigint NOT NULL,
                    to_assignment_id bigint NOT NULL,
                    from_vehicle_id bigint NOT NULL,
                    to_vehicle_id bigint NOT NULL,
                    changed_on date NOT NULL,
                    reason text NOT NULL,
                    changed_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    CONSTRAINT rental_vehicle_changes_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rental_vehicle_changes_agreement_day_unique UNIQUE (rental_agreement_id, changed_on),
                    CONSTRAINT rental_vehicle_changes_vehicles_check CHECK (from_vehicle_id <> to_vehicle_id),
                    CONSTRAINT rental_vehicle_changes_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT rental_vehicle_changes_agreement_foreign FOREIGN KEY (rental_agreement_id, business_id) REFERENCES rental_agreements(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_vehicle_changes_from_assignment_foreign FOREIGN KEY (from_assignment_id, business_id) REFERENCES vehicle_assignments(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_vehicle_changes_to_assignment_foreign FOREIGN KEY (to_assignment_id, business_id) REFERENCES vehicle_assignments(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_vehicle_changes_from_vehicle_foreign FOREIGN KEY (from_vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT rental_vehicle_changes_to_vehicle_foreign FOREIGN KEY (to_vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    {$user('changed_by', 'rental_vehicle_changes')}
                )
            ");
            $db->statement('CREATE INDEX rental_vehicle_changes_business_id_index ON rental_vehicle_changes (business_id)');
            foreach (['from_assignment_id', 'to_assignment_id', 'from_vehicle_id', 'to_vehicle_id', 'changed_by'] as $col) {
                $db->statement("CREATE INDEX rental_vehicle_changes_{$col}_index ON rental_vehicle_changes ({$col})");
            }

            $db->statement("
                CREATE TABLE rent_reconciliations (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    from_date date NOT NULL,
                    to_date date NOT NULL,
                    expected numeric(18,2) NOT NULL,
                    collected numeric(18,2) NOT NULL,
                    by_method jsonb NOT NULL DEFAULT '[]'::jsonb,
                    counted jsonb NOT NULL DEFAULT '{}'::jsonb,
                    pending_amount numeric(18,2) NOT NULL DEFAULT 0,
                    notes text NULL,
                    closed_by bigint NULL,
                    closed_at timestamp(0) without time zone NOT NULL,
                    reopened_by bigint NULL,
                    reopened_at timestamp(0) without time zone NULL,
                    reopen_reason text NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT rent_reconciliations_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT rent_reconciliations_dates_check CHECK (to_date >= from_date AND to_date <= from_date + 366),
                    CONSTRAINT rent_reconciliations_reopen_check CHECK ((reopened_at IS NULL) = (reopen_reason IS NULL)),
                    CONSTRAINT rent_reconciliations_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    {$user('closed_by', 'rent_reconciliations')},
                    {$user('reopened_by', 'rent_reconciliations')}
                )
            ");
            $db->statement('CREATE INDEX rent_reconciliations_business_id_index ON rent_reconciliations (business_id)');
            $db->statement('CREATE INDEX rent_reconciliations_business_dates_index ON rent_reconciliations (business_id, from_date, to_date) WHERE reopened_at IS NULL');
            $db->statement('CREATE INDEX rent_reconciliations_closed_by_index ON rent_reconciliations (closed_by)');
            $db->statement('CREATE INDEX rent_reconciliations_reopened_by_index ON rent_reconciliations (reopened_by)');

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            foreach (self::TABLES as $table) {
                $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
                // Rent is admin-based (rent.* / suspensions.* permissions are admin-only).
                $db->statement("CREATE POLICY {$table}_admin ON {$table} FOR ALL
                    USING (current_setting('app.role', true) = 'admin')
                    WITH CHECK (current_setting('app.role', true) = 'admin')");
                $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$role}");
                $db->statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$role}");
            }
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $counts = [];
            foreach (self::TABLES as $table) {
                $db->statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
                $n = $db->table($table)->count();
                if ($n > 0) {
                    $counts[] = "{$table}: {$n}";
                }
            }
            if ($counts !== []) {
                throw new RuntimeException('Rent V4 tables migration (down) stopped before any change. Rows exist ('.implode(', ', $counts).').');
            }
            foreach (array_reverse(self::TABLES) as $table) {
                $db->statement("DROP TABLE {$table}");
            }
        });
    }

    private function assertUpPreflight(Connection $db): void
    {
        $problems = [];
        foreach (self::TABLES as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                $problems[] = "{$table} already exists.";
            }
        }
        foreach (['rental_agreements', 'vehicle_assignments', 'vehicles'] as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r === null) {
                $problems[] = "{$table} is missing.";
            }
        }
        if ($problems !== []) {
            throw new RuntimeException('Rent V4 tables migration (up) stopped before any change. '.implode(' ', $problems));
        }
    }
};
