<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery Phase 2, stage P2-3: wastage, approved by the owner.
 *
 * - wastage_entries: shop, date, reason, note, optional responsible employee, optional machine
 *   counter and pages (they count as accounted in the counter reconciliation once approved),
 *   status pending → approved | rejected, approved → reversed; who decided and when.
 * - wastage_lines: product and quantity; the unit cost is fixed at approval (average cost).
 * - stock_movements: wastage (on approval) and wastage_revert (on reversal), referenced as wastage.
 * - roles: the built-in Seller and Store Keeper of every existing stationery business get
 *   wastage.record (new businesses take it from Permissions::TYPE_DEFAULTS).
 *
 * Additive. One transaction with a 10-second lock_timeout; stops before any change if a table exists.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    public const REASONS = ['printing_error', 'paper_jam', 'colour_error', 'damaged_spiral', 'damaged_pouch', 'test_print', 'cancelled_job', 'internal_use', 'other'];

    private const MOVEMENTS_BEFORE = ['purchase', 'distribution_out', 'distribution_in', 'distribution_revert', 'distribution_cancel', 'sale', 'sale_revert', 'adjustment', 'purchase_correction', 'service_use', 'service_use_revert'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private static function list(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }

    private function movementTypes(Connection $db, array $types): void
    {
        $db->statement('ALTER TABLE stock_movements DROP CONSTRAINT stock_movements_movement_type_check');
        $db->statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_movement_type_check CHECK (movement_type::text = ANY (ARRAY['.self::list($types).']))');
    }

    /** Adds or removes wastage.record on existing stationery built-in Sellers and Store Keepers (RLS lifted for these statements only). */
    private function builtinGrant(Connection $db, bool $grant): void
    {
        $db->statement('ALTER TABLE roles NO FORCE ROW LEVEL SECURITY');
        $db->statement($grant
            ? "UPDATE roles SET permissions = permissions || '[\"wastage.record\"]'::jsonb, updated_at = now()
                WHERE is_builtin AND base_role IN ('seller', 'store_keeper') AND NOT permissions @> '[\"wastage.record\"]'::jsonb
                AND business_id IN (SELECT id FROM businesses WHERE business_type = 'stationery')"
            : "UPDATE roles SET permissions = permissions - 'wastage.record' WHERE permissions @> '[\"wastage.record\"]'::jsonb");
        $db->statement('ALTER TABLE roles FORCE ROW LEVEL SECURITY');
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
            foreach (['wastage_entries', 'wastage_lines'] as $table) {
                if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                    throw new RuntimeException("Wastage migration (up) stopped before any change. {$table} already exists.");
                }
            }
            $expr = self::CURRENT_BUSINESS;
            $anyBase = "current_setting('app.role', true) = ANY (ARRAY['admin'::text, 'store_keeper'::text, 'seller'::text])";
            $user = fn (string $col, string $onDelete) => "CONSTRAINT wastage_entries_{$col}_foreign FOREIGN KEY ({$col}, business_id) REFERENCES users(id, business_id) ON DELETE {$onDelete}";

            $db->statement("
                CREATE TABLE wastage_entries (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    location_id bigint NOT NULL,
                    entry_date date NOT NULL,
                    reason varchar(20) NOT NULL,
                    note varchar(255) NULL,
                    responsible_user_id bigint NULL,
                    asset_id bigint NULL,
                    counter varchar(6) NULL,
                    pages integer NOT NULL DEFAULT 0,
                    status varchar(10) NOT NULL DEFAULT 'pending',
                    total_cost numeric(14,2) NULL,
                    recorded_by bigint NOT NULL,
                    decided_by bigint NULL,
                    decided_at timestamp(0) without time zone NULL,
                    decision_note varchar(255) NULL,
                    reversed_by bigint NULL,
                    reversed_at timestamp(0) without time zone NULL,
                    reverse_note varchar(255) NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT wastage_entries_reason_check CHECK (reason::text = ANY (ARRAY[".self::list(self::REASONS)."])),
                    CONSTRAINT wastage_entries_status_check CHECK (status::text = ANY (ARRAY['pending'::text, 'approved'::text, 'rejected'::text, 'reversed'::text])),
                    CONSTRAINT wastage_entries_machine_check CHECK (
                        (asset_id IS NULL AND counter IS NULL AND pages = 0)
                        OR (asset_id IS NOT NULL AND counter::text = ANY (ARRAY['bw'::text, 'colour'::text]) AND pages > 0)),
                    CONSTRAINT wastage_entries_decided_check CHECK ((status = 'pending') = (decided_at IS NULL)),
                    CONSTRAINT wastage_entries_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT wastage_entries_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT wastage_entries_location_id_foreign FOREIGN KEY (location_id, business_id) REFERENCES locations(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT wastage_entries_asset_id_foreign FOREIGN KEY (asset_id, business_id) REFERENCES assets(id, business_id) ON DELETE RESTRICT,
                    {$user('responsible_user_id', 'SET NULL (responsible_user_id)')},
                    {$user('recorded_by', 'RESTRICT')},
                    {$user('decided_by', 'SET NULL (decided_by)')},
                    {$user('reversed_by', 'SET NULL (reversed_by)')}
                )
            ");
            $db->statement('CREATE INDEX wastage_entries_date_index ON wastage_entries (business_id, entry_date)');
            $db->statement('CREATE INDEX wastage_entries_asset_index ON wastage_entries (asset_id, entry_date)');
            // Every base records; the app limits non-admins to their shop and keeps decisions to wastage.approve.
            $this->secure($db, 'wastage_entries', 'SELECT, INSERT, UPDATE', [
                "CREATE POLICY wastage_entries_select ON wastage_entries FOR SELECT USING ({$anyBase})",
                "CREATE POLICY wastage_entries_insert ON wastage_entries FOR INSERT WITH CHECK ({$anyBase})",
                "CREATE POLICY wastage_entries_update ON wastage_entries FOR UPDATE USING (current_setting('app.role', true) = 'admin')",
            ]);

            $db->statement("
                CREATE TABLE wastage_lines (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    wastage_entry_id bigint NOT NULL,
                    product_id bigint NOT NULL,
                    quantity numeric(12,3) NOT NULL,
                    unit_cost numeric(14,4) NULL,
                    CONSTRAINT wastage_lines_quantity_check CHECK (quantity > 0),
                    CONSTRAINT wastage_lines_entry_product_unique UNIQUE (wastage_entry_id, product_id),
                    CONSTRAINT wastage_lines_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT wastage_lines_entry_foreign FOREIGN KEY (wastage_entry_id, business_id) REFERENCES wastage_entries(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT wastage_lines_product_id_foreign FOREIGN KEY (product_id, business_id) REFERENCES products(id, business_id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX wastage_lines_product_index ON wastage_lines (product_id)');
            $this->secure($db, 'wastage_lines', 'SELECT, INSERT, UPDATE', [
                "CREATE POLICY wastage_lines_select ON wastage_lines FOR SELECT USING ({$anyBase})",
                "CREATE POLICY wastage_lines_insert ON wastage_lines FOR INSERT WITH CHECK ({$anyBase})",
                "CREATE POLICY wastage_lines_update ON wastage_lines FOR UPDATE USING (current_setting('app.role', true) = 'admin')",
            ]);

            $this->movementTypes($db, [...self::MOVEMENTS_BEFORE, 'wastage', 'wastage_revert']);
            $this->builtinGrant($db, true);
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $db->statement('ALTER TABLE wastage_entries NO FORCE ROW LEVEL SECURITY');
            $entries = $db->table('wastage_entries')->count();
            $moves = $db->table('stock_movements')->whereIn('movement_type', ['wastage', 'wastage_revert'])->count();
            if ($entries > 0 || $moves > 0) {
                throw new RuntimeException("Wastage migration (down) stopped before any change. {$entries} entries and {$moves} wastage stock movements exist.");
            }
            $this->builtinGrant($db, false);
            $this->movementTypes($db, self::MOVEMENTS_BEFORE);
            $db->statement('DROP TABLE wastage_lines');
            $db->statement('DROP TABLE wastage_entries');
        });
    }
};
