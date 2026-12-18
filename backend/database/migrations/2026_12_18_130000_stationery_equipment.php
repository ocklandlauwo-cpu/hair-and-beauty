<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery Phase 2, stage P2-1: the equipment register.
 *
 * - assets: machines and other assets with cost, residual value and useful life (straight-line
 *   depreciation is computed in the app), status, and which counters a printer has (used by P2-2).
 * - asset_maintenance: append-only log. A maintenance cost is also written as an expense
 *   (category maintenance), linked here, so it is counted once.
 * - expenses: category maintenance is allowed, and a (id, business_id) key for the composite FK.
 *
 * Admin base only (equipment.manage is checked in the app). Additive. One transaction with a
 * 10-second lock_timeout; stops before any change if a table exists.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    public const KINDS = ['photocopier', 'printer', 'binding_machine', 'laminator', 'scanner', 'camera', 'computer', 'ups', 'paper_cutter', 'other'];

    public const MAINTENANCE_KINDS = ['service', 'repair', 'part', 'battery'];

    private const EXPENSE_CATEGORIES_BEFORE = ['salary', 'security', 'electricity', 'cleanliness', 'rent', 'transport'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private static function list(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }

    private function expenseCategories(Connection $db, array $categories): void
    {
        $db->statement('ALTER TABLE expenses DROP CONSTRAINT expenses_category_check');
        $db->statement('ALTER TABLE expenses ADD CONSTRAINT expenses_category_check CHECK (category::text = ANY (ARRAY['.self::list($categories).']))');
    }

    private function secure(Connection $db, string $table, string $grants, array $policies): void
    {
        $expr = self::CURRENT_BUSINESS;
        $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
        $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
        foreach ($policies as $sql) {
            $db->statement($sql);
        }
        $db->statement("GRANT {$grants} ON {$table} TO {$role}");
        $db->statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$role}");
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            foreach (['assets', 'asset_maintenance'] as $table) {
                if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                    throw new RuntimeException("Equipment migration (up) stopped before any change. {$table} already exists.");
                }
            }
            $expr = self::CURRENT_BUSINESS;
            $admin = "current_setting('app.role', true) = 'admin'";
            // Tenant foreign keys carry business_id on both sides: expenses gets the composite key.
            if ($db->selectOne("SELECT 1 AS x FROM pg_constraint WHERE conname = 'expenses_id_business_id_unique'") === null) {
                $db->statement('ALTER TABLE expenses ADD CONSTRAINT expenses_id_business_id_unique UNIQUE (id, business_id)');
            }

            $db->statement("
                CREATE TABLE assets (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    location_id bigint NOT NULL,
                    code varchar(30) NOT NULL,
                    name varchar(100) NOT NULL,
                    kind varchar(20) NOT NULL,
                    serial_number varchar(60) NULL,
                    purchase_date date NOT NULL,
                    cost numeric(14,2) NOT NULL,
                    residual_value numeric(14,2) NOT NULL DEFAULT 0,
                    useful_life_months integer NOT NULL,
                    warranty_expires_on date NULL,
                    status varchar(15) NOT NULL DEFAULT 'in_use',
                    retired_on date NULL,
                    has_bw_counter boolean NOT NULL DEFAULT false,
                    has_colour_counter boolean NOT NULL DEFAULT false,
                    notes text NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT assets_kind_check CHECK (kind::text = ANY (ARRAY[".self::list(self::KINDS)."])),
                    CONSTRAINT assets_status_check CHECK (status::text = ANY (ARRAY['in_use'::text, 'under_repair'::text, 'retired'::text])),
                    CONSTRAINT assets_cost_check CHECK (cost >= 0 AND residual_value >= 0 AND residual_value <= cost),
                    CONSTRAINT assets_life_check CHECK (useful_life_months BETWEEN 1 AND 600),
                    CONSTRAINT assets_retired_check CHECK ((status = 'retired') = (retired_on IS NOT NULL)),
                    CONSTRAINT assets_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT assets_business_id_code_unique UNIQUE (business_id, code),
                    CONSTRAINT assets_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT assets_location_id_foreign FOREIGN KEY (location_id, business_id) REFERENCES locations(id, business_id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX assets_location_id_index ON assets (location_id)');
            $this->secure($db, 'assets', 'SELECT, INSERT, UPDATE', [
                "CREATE POLICY assets_select ON assets FOR SELECT USING ({$admin})",
                "CREATE POLICY assets_insert ON assets FOR INSERT WITH CHECK ({$admin})",
                "CREATE POLICY assets_update ON assets FOR UPDATE USING ({$admin})",
            ]);

            $db->statement("
                CREATE TABLE asset_maintenance (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    asset_id bigint NOT NULL,
                    maintenance_date date NOT NULL,
                    kind varchar(10) NOT NULL,
                    description varchar(255) NOT NULL,
                    cost numeric(12,2) NOT NULL DEFAULT 0,
                    next_due_on date NULL,
                    expense_id bigint NULL,
                    recorded_by bigint NOT NULL,
                    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT asset_maintenance_kind_check CHECK (kind::text = ANY (ARRAY[".self::list(self::MAINTENANCE_KINDS).'])),
                    CONSTRAINT asset_maintenance_cost_check CHECK (cost >= 0),
                    CONSTRAINT asset_maintenance_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT asset_maintenance_asset_id_foreign FOREIGN KEY (asset_id, business_id) REFERENCES assets(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT asset_maintenance_expense_id_foreign FOREIGN KEY (expense_id, business_id) REFERENCES expenses(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT asset_maintenance_recorded_by_foreign FOREIGN KEY (recorded_by, business_id) REFERENCES users(id, business_id) ON DELETE RESTRICT
                )
            ');
            $db->statement('CREATE INDEX asset_maintenance_asset_id_index ON asset_maintenance (asset_id, maintenance_date)');
            $db->statement('CREATE TRIGGER trg_asset_maintenance_immutable BEFORE DELETE OR UPDATE ON asset_maintenance FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_update()');
            $this->secure($db, 'asset_maintenance', 'SELECT, INSERT', [
                "CREATE POLICY asset_maintenance_select ON asset_maintenance FOR SELECT USING ({$admin})",
                "CREATE POLICY asset_maintenance_insert ON asset_maintenance FOR INSERT WITH CHECK ({$admin})",
            ]);

            $this->expenseCategories($db, [...self::EXPENSE_CATEGORIES_BEFORE, 'maintenance']);
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $db->statement('ALTER TABLE assets NO FORCE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE expenses NO FORCE ROW LEVEL SECURITY');
            $assets = $db->table('assets')->count();
            $expenses = $db->table('expenses')->where('category', 'maintenance')->count();
            if ($assets > 0 || $expenses > 0) {
                throw new RuntimeException("Equipment migration (down) stopped before any change. {$assets} assets and {$expenses} maintenance expenses exist.");
            }
            $this->expenseCategories($db, self::EXPENSE_CATEGORIES_BEFORE);
            $db->statement('DROP TABLE asset_maintenance');
            $db->statement('DROP TABLE assets');
            $db->statement('ALTER TABLE expenses DROP CONSTRAINT IF EXISTS expenses_id_business_id_unique');
            $db->statement('ALTER TABLE expenses FORCE ROW LEVEL SECURITY');
        });
    }
};
