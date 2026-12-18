<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery stage 3: services, their material recipes, and service lines on sales.
 *
 * - services: name, activity, charging unit, fixed price, active. Read by every base role (sellers
 *   sell them); written by the admin base (services.manage is checked in the app).
 * - service_materials: the recipe, products used per charged unit; per_sheet lines use one sheet
 *   for two sides when a sale line is duplex.
 * - sale_services: a sale's service lines, apart from sale_items so product reports are unchanged.
 *   Immutable like sale_items; read like sale_items (admin/store keeper, or the seller's shops).
 * - stock_movements: two new types, service_use (materials taken by a service line, referenced
 *   as sale_service) and service_use_revert (given back when the sale is reverted).
 *
 * Additive. One transaction with a 10-second lock_timeout; stops before any change if a table exists.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    public const ACTIVITIES = ['printing', 'photocopy', 'scanning', 'binding', 'lamination', 'passport', 'typing', 'internet', 'online_applications', 'design', 'stamps', 'other'];

    public const CHARGE_UNITS = ['page', 'document', 'piece', 'set', 'minute', 'hour', 'application'];

    private const MOVEMENTS_BEFORE = ['purchase', 'distribution_out', 'distribution_in', 'distribution_revert', 'distribution_cancel', 'sale', 'sale_revert', 'adjustment', 'purchase_correction'];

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

    /** RLS on a tenant table: the business isolation policy plus the given permissive policies. */
    private function secure(Connection $db, string $table, array $policies, string $grants): void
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
            foreach (['services', 'service_materials', 'sale_services'] as $table) {
                if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                    throw new RuntimeException("Stationery services migration (up) stopped before any change. {$table} already exists.");
                }
            }
            $expr = self::CURRENT_BUSINESS;
            $anyBase = "current_setting('app.role', true) = ANY (ARRAY['admin'::text, 'store_keeper'::text, 'seller'::text])";
            $admin = "current_setting('app.role', true) = 'admin'";

            $db->statement("
                CREATE TABLE services (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    name varchar(100) NOT NULL,
                    activity varchar(30) NOT NULL,
                    charge_unit varchar(20) NOT NULL,
                    price numeric(12,2) NOT NULL,
                    is_active boolean NOT NULL DEFAULT true,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT services_activity_check CHECK (activity::text = ANY (ARRAY[".self::list(self::ACTIVITIES).'])),
                    CONSTRAINT services_charge_unit_check CHECK (charge_unit::text = ANY (ARRAY['.self::list(self::CHARGE_UNITS).'])),
                    CONSTRAINT services_price_check CHECK (price >= 0),
                    CONSTRAINT services_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT services_business_id_name_unique UNIQUE (business_id, name),
                    CONSTRAINT services_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id)
                )
            ');
            $this->secure($db, 'services', [
                "CREATE POLICY services_select ON services FOR SELECT USING ({$anyBase})",
                "CREATE POLICY services_insert ON services FOR INSERT WITH CHECK ({$admin})",
                "CREATE POLICY services_update ON services FOR UPDATE USING ({$admin})",
            ], 'SELECT, INSERT, UPDATE');

            $db->statement("
                CREATE TABLE service_materials (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    service_id bigint NOT NULL,
                    product_id bigint NOT NULL,
                    quantity numeric(12,3) NOT NULL,
                    per_sheet boolean NOT NULL DEFAULT false,
                    CONSTRAINT service_materials_quantity_check CHECK (quantity > 0),
                    CONSTRAINT service_materials_service_product_unique UNIQUE (service_id, product_id),
                    CONSTRAINT service_materials_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT service_materials_service_id_foreign FOREIGN KEY (service_id, business_id) REFERENCES services(id, business_id) ON DELETE CASCADE,
                    CONSTRAINT service_materials_product_id_foreign FOREIGN KEY (product_id, business_id) REFERENCES products(id, business_id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX service_materials_product_id_index ON service_materials (product_id)');
            $this->secure($db, 'service_materials', [
                "CREATE POLICY service_materials_select ON service_materials FOR SELECT USING ({$anyBase})",
                "CREATE POLICY service_materials_insert ON service_materials FOR INSERT WITH CHECK ({$admin})",
                "CREATE POLICY service_materials_delete ON service_materials FOR DELETE USING ({$admin})",
            ], 'SELECT, INSERT, DELETE');

            $ownShops = "(s.location_id)::text = ANY (ARRAY(SELECT jsonb_array_elements_text((COALESCE(NULLIF(current_setting('app.location_ids', true), ''), '[]'))::jsonb)))";
            $db->statement("
                CREATE TABLE sale_services (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    sale_id bigint NOT NULL,
                    service_id bigint NOT NULL,
                    quantity numeric(12,3) NOT NULL,
                    duplex boolean NOT NULL DEFAULT false,
                    unit_price numeric(12,2) NOT NULL,
                    material_cost numeric(14,2) NOT NULL DEFAULT 0,
                    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT sale_services_quantity_check CHECK (quantity > 0),
                    CONSTRAINT sale_services_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT sale_services_sale_id_foreign FOREIGN KEY (sale_id, business_id) REFERENCES sales(id, business_id) ON DELETE CASCADE,
                    CONSTRAINT sale_services_service_id_foreign FOREIGN KEY (service_id, business_id) REFERENCES services(id, business_id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX sale_services_sale_id_index ON sale_services (sale_id)');
            $db->statement('CREATE INDEX sale_services_service_id_index ON sale_services (service_id)');
            $db->statement('CREATE TRIGGER trg_sale_services_immutable BEFORE DELETE OR UPDATE ON sale_services FOR EACH ROW EXECUTE FUNCTION fn_prevent_immutable_update()');
            $this->secure($db, 'sale_services', [
                "CREATE POLICY sale_services_select ON sale_services FOR SELECT USING (
                    current_setting('app.role', true) = ANY (ARRAY['admin'::text, 'store_keeper'::text])
                    OR EXISTS (SELECT 1 FROM sales s WHERE s.id = sale_services.sale_id AND {$ownShops}))",
                "CREATE POLICY sale_services_insert ON sale_services FOR INSERT WITH CHECK ({$anyBase})",
            ], 'SELECT, INSERT');

            $this->movementTypes($db, [...self::MOVEMENTS_BEFORE, 'service_use', 'service_use_revert']);
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $used = $db->table('stock_movements')->whereIn('movement_type', ['service_use', 'service_use_revert'])->count();
            $db->statement('ALTER TABLE sale_services NO FORCE ROW LEVEL SECURITY');
            $lines = $db->table('sale_services')->count();
            if ($used > 0 || $lines > 0) {
                throw new RuntimeException("Stationery services migration (down) stopped before any change. {$lines} service lines and {$used} service stock movements exist.");
            }
            $this->movementTypes($db, self::MOVEMENTS_BEFORE);
            $db->statement('DROP TABLE sale_services');
            $db->statement('DROP TABLE service_materials');
            $db->statement('DROP TABLE services');
        });
    }
};
