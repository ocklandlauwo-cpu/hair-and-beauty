<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle V5 tenant tables: vehicle_expenses (money spent on a vehicle or the business; voided, never
 * deleted), vehicle_incidents (accidents, theft, breakdowns, repossessions; resolved, never deleted)
 * and fleet_reminders (dated expiries such as insurance or road licence). Additive.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private const TABLES = ['vehicle_expenses', 'vehicle_incidents', 'fleet_reminders'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private static function list(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->assertUpPreflight($db);

            $expr = self::CURRENT_BUSINESS;
            $user = fn (string $col, string $table) => "CONSTRAINT {$table}_{$col}_foreign FOREIGN KEY ({$col}, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL ({$col})";
            $categories = self::list(['maintenance', 'repair', 'insurance', 'fuel', 'permit', 'personnel', 'accident_recovery', 'transfer', 'other']);

            $db->statement("
                CREATE TABLE vehicle_expenses (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    vehicle_id bigint NULL,
                    category varchar(20) NOT NULL,
                    amount numeric(18,2) NOT NULL,
                    spent_on date NOT NULL,
                    borne_by varchar(10) NOT NULL DEFAULT 'business',
                    driver_id bigint NULL,
                    payment_method varchar(50) NULL,
                    reference varchar(100) NULL,
                    description text NOT NULL,
                    recorded_by bigint NULL,
                    voided_at timestamp(0) without time zone NULL,
                    voided_by bigint NULL,
                    void_reason text NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT vehicle_expenses_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT vehicle_expenses_category_check CHECK (category::text = ANY (ARRAY[{$categories}])),
                    CONSTRAINT vehicle_expenses_amount_check CHECK (amount > 0),
                    CONSTRAINT vehicle_expenses_borne_by_check CHECK (borne_by::text = ANY (ARRAY['business'::text, 'driver'::text])),
                    CONSTRAINT vehicle_expenses_void_check CHECK ((voided_at IS NULL) = (void_reason IS NULL)),
                    CONSTRAINT vehicle_expenses_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT vehicle_expenses_vehicle_id_foreign FOREIGN KEY (vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT vehicle_expenses_driver_id_foreign FOREIGN KEY (driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE RESTRICT,
                    {$user('recorded_by', 'vehicle_expenses')},
                    {$user('voided_by', 'vehicle_expenses')}
                )
            ");
            $db->statement('CREATE INDEX vehicle_expenses_business_spent_index ON vehicle_expenses (business_id, spent_on)');
            foreach (['vehicle_id', 'driver_id', 'recorded_by', 'voided_by'] as $col) {
                $db->statement("CREATE INDEX vehicle_expenses_{$col}_index ON vehicle_expenses ({$col})");
            }

            $types = self::list(['accident', 'theft', 'breakdown', 'repossession', 'other']);
            $db->statement("
                CREATE TABLE vehicle_incidents (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    vehicle_id bigint NOT NULL,
                    driver_id bigint NULL,
                    type varchar(20) NOT NULL,
                    occurred_on date NOT NULL,
                    location varchar(200) NULL,
                    description text NOT NULL,
                    police_reference varchar(100) NULL,
                    authorization_reference varchar(200) NULL,
                    estimated_loss numeric(18,2) NULL,
                    insurance_claim_reference varchar(100) NULL,
                    insurance_status varchar(10) NOT NULL DEFAULT 'none',
                    insurance_amount numeric(18,2) NULL,
                    status varchar(10) NOT NULL DEFAULT 'open',
                    resolution text NULL,
                    resolved_on date NULL,
                    resolved_by bigint NULL,
                    reported_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT vehicle_incidents_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT vehicle_incidents_type_check CHECK (type::text = ANY (ARRAY[{$types}])),
                    CONSTRAINT vehicle_incidents_insurance_status_check CHECK (insurance_status::text = ANY (ARRAY['none'::text, 'claimed'::text, 'paid'::text, 'rejected'::text])),
                    CONSTRAINT vehicle_incidents_status_check CHECK (status::text = ANY (ARRAY['open'::text, 'resolved'::text])),
                    CONSTRAINT vehicle_incidents_resolved_check CHECK ((status = 'resolved') = (resolved_on IS NOT NULL) AND (status = 'resolved') = (resolution IS NOT NULL)),
                    CONSTRAINT vehicle_incidents_repossession_check CHECK (type <> 'repossession' OR authorization_reference IS NOT NULL),
                    CONSTRAINT vehicle_incidents_money_check CHECK ((estimated_loss IS NULL OR estimated_loss >= 0) AND (insurance_amount IS NULL OR insurance_amount >= 0)),
                    CONSTRAINT vehicle_incidents_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT vehicle_incidents_vehicle_id_foreign FOREIGN KEY (vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT vehicle_incidents_driver_id_foreign FOREIGN KEY (driver_id, business_id) REFERENCES drivers(id, business_id) ON DELETE RESTRICT,
                    {$user('resolved_by', 'vehicle_incidents')},
                    {$user('reported_by', 'vehicle_incidents')}
                )
            ");
            $db->statement('CREATE INDEX vehicle_incidents_business_status_index ON vehicle_incidents (business_id, status)');
            foreach (['vehicle_id', 'driver_id', 'resolved_by', 'reported_by'] as $col) {
                $db->statement("CREATE INDEX vehicle_incidents_{$col}_index ON vehicle_incidents ({$col})");
            }

            $kinds = self::list(['insurance', 'road_licence', 'permit', 'inspection', 'service', 'other']);
            $db->statement("
                CREATE TABLE fleet_reminders (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    vehicle_id bigint NOT NULL,
                    kind varchar(20) NOT NULL,
                    title varchar(100) NULL,
                    due_on date NOT NULL,
                    remind_days_before smallint NOT NULL DEFAULT 14,
                    notes text NULL,
                    done_at timestamp(0) without time zone NULL,
                    done_by bigint NULL,
                    done_note text NULL,
                    created_by bigint NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT fleet_reminders_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT fleet_reminders_kind_check CHECK (kind::text = ANY (ARRAY[{$kinds}])),
                    CONSTRAINT fleet_reminders_days_check CHECK (remind_days_before BETWEEN 0 AND 180),
                    CONSTRAINT fleet_reminders_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT fleet_reminders_vehicle_id_foreign FOREIGN KEY (vehicle_id, business_id) REFERENCES vehicles(id, business_id) ON DELETE RESTRICT,
                    {$user('done_by', 'fleet_reminders')},
                    {$user('created_by', 'fleet_reminders')}
                )
            ");
            $db->statement('CREATE INDEX fleet_reminders_business_open_index ON fleet_reminders (business_id, due_on) WHERE done_at IS NULL');
            foreach (['vehicle_id', 'done_by', 'created_by'] as $col) {
                $db->statement("CREATE INDEX fleet_reminders_{$col}_index ON fleet_reminders ({$col})");
            }

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            foreach (self::TABLES as $table) {
                $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
                // Fleet is admin-based (fleet.* permissions are admin-only).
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
                throw new RuntimeException('Fleet V5 tables migration (down) stopped before any change. Rows exist ('.implode(', ', $counts).').');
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
        foreach (['vehicles', 'drivers'] as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r === null) {
                $problems[] = "{$table} is missing.";
            }
        }
        if ($problems !== []) {
            throw new RuntimeException('Fleet V5 tables migration (up) stopped before any change. '.implode(' ', $problems));
        }
    }
};
