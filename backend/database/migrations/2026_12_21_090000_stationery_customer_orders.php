<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery Phase 2, stage P2-4: customer orders, their payments, and customer debt.
 *
 * - customer_orders: customer, shop, status (quotation → confirmed → in_progress → completed →
 *   delivered; cancelled before completion), collection deadline, assigned employee, total;
 *   sale_id once completed (the sale that took the stock and counts the revenue).
 * - customer_order_lines: product (base or pack) or service lines at the quoted price.
 * - order_payments: deposits, part payments and refunds (negative), with method and date; voided
 *   by the owner with a reason, never deleted. These are the money in for an order.
 * - sales.customer_order_id: the sale made by an order, so money-in reports count the payments
 *   instead of the sale.
 * - roles: the built-in Seller of every existing stationery business gets orders.manage.
 *
 * Additive. One transaction with a 10-second lock_timeout; stops before any change if a table exists.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private function builtinGrant(Connection $db, bool $grant): void
    {
        $db->statement('ALTER TABLE roles NO FORCE ROW LEVEL SECURITY');
        $db->statement($grant
            ? "UPDATE roles SET permissions = permissions || '[\"orders.manage\"]'::jsonb, updated_at = now()
                WHERE is_builtin AND base_role = 'seller' AND NOT permissions @> '[\"orders.manage\"]'::jsonb
                AND business_id IN (SELECT id FROM businesses WHERE business_type = 'stationery')"
            : "UPDATE roles SET permissions = permissions - 'orders.manage' WHERE permissions @> '[\"orders.manage\"]'::jsonb");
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
            foreach (['customer_orders', 'customer_order_lines', 'order_payments'] as $table) {
                if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                    throw new RuntimeException("Customer orders migration (up) stopped before any change. {$table} already exists.");
                }
            }
            $expr = self::CURRENT_BUSINESS;
            $anyBase = "current_setting('app.role', true) = ANY (ARRAY['admin'::text, 'store_keeper'::text, 'seller'::text])";
            $admin = "current_setting('app.role', true) = 'admin'";
            $user = fn (string $table, string $col, string $onDelete) => "CONSTRAINT {$table}_{$col}_foreign FOREIGN KEY ({$col}, business_id) REFERENCES users(id, business_id) ON DELETE {$onDelete}";

            $db->statement("
                CREATE TABLE customer_orders (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    location_id bigint NOT NULL,
                    client_id bigint NOT NULL,
                    status varchar(12) NOT NULL DEFAULT 'quotation',
                    due_date date NULL,
                    assigned_user_id bigint NULL,
                    notes varchar(500) NULL,
                    total numeric(14,2) NOT NULL DEFAULT 0,
                    sale_id bigint NULL,
                    created_by bigint NOT NULL,
                    confirmed_at timestamp(0) without time zone NULL,
                    completed_at timestamp(0) without time zone NULL,
                    completed_by bigint NULL,
                    delivered_at timestamp(0) without time zone NULL,
                    delivered_by bigint NULL,
                    cancelled_at timestamp(0) without time zone NULL,
                    cancelled_by bigint NULL,
                    cancel_reason varchar(255) NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT customer_orders_status_check CHECK (status::text = ANY (ARRAY['quotation'::text, 'confirmed'::text, 'in_progress'::text, 'completed'::text, 'delivered'::text, 'cancelled'::text])),
                    CONSTRAINT customer_orders_total_check CHECK (total >= 0),
                    CONSTRAINT customer_orders_sale_check CHECK ((sale_id IS NOT NULL) = (status::text = ANY (ARRAY['completed'::text, 'delivered'::text]))),
                    CONSTRAINT customer_orders_cancel_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL)),
                    CONSTRAINT customer_orders_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT customer_orders_sale_unique UNIQUE (sale_id),
                    CONSTRAINT customer_orders_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT customer_orders_location_id_foreign FOREIGN KEY (location_id, business_id) REFERENCES locations(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT customer_orders_client_id_foreign FOREIGN KEY (client_id, business_id) REFERENCES clients(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT customer_orders_sale_id_foreign FOREIGN KEY (sale_id, business_id) REFERENCES sales(id, business_id) ON DELETE RESTRICT,
                    {$user('customer_orders', 'assigned_user_id', 'SET NULL (assigned_user_id)')},
                    {$user('customer_orders', 'created_by', 'RESTRICT')},
                    {$user('customer_orders', 'completed_by', 'SET NULL (completed_by)')},
                    {$user('customer_orders', 'delivered_by', 'SET NULL (delivered_by)')},
                    {$user('customer_orders', 'cancelled_by', 'SET NULL (cancelled_by)')}
                )
            ");
            $db->statement('CREATE INDEX customer_orders_status_index ON customer_orders (business_id, status)');
            $db->statement('CREATE INDEX customer_orders_client_index ON customer_orders (client_id)');
            $this->secure($db, 'customer_orders', 'SELECT, INSERT, UPDATE', [
                "CREATE POLICY customer_orders_select ON customer_orders FOR SELECT USING ({$anyBase})",
                "CREATE POLICY customer_orders_insert ON customer_orders FOR INSERT WITH CHECK ({$anyBase})",
                "CREATE POLICY customer_orders_update ON customer_orders FOR UPDATE USING ({$anyBase})",
            ]);

            $db->statement("
                CREATE TABLE customer_order_lines (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    customer_order_id bigint NOT NULL,
                    product_id bigint NULL,
                    service_id bigint NULL,
                    unit varchar(4) NOT NULL DEFAULT 'base',
                    quantity numeric(12,3) NOT NULL,
                    duplex boolean NOT NULL DEFAULT false,
                    unit_price numeric(12,2) NOT NULL,
                    line_total numeric(14,2) NOT NULL,
                    CONSTRAINT customer_order_lines_kind_check CHECK ((product_id IS NULL) <> (service_id IS NULL)),
                    CONSTRAINT customer_order_lines_unit_check CHECK (unit::text = ANY (ARRAY['base'::text, 'pack'::text]) AND (unit = 'base' OR product_id IS NOT NULL)),
                    CONSTRAINT customer_order_lines_values_check CHECK (quantity > 0 AND unit_price >= 0 AND line_total >= 0),
                    CONSTRAINT customer_order_lines_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT customer_order_lines_order_foreign FOREIGN KEY (customer_order_id, business_id) REFERENCES customer_orders(id, business_id) ON DELETE CASCADE,
                    CONSTRAINT customer_order_lines_product_foreign FOREIGN KEY (product_id, business_id) REFERENCES products(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT customer_order_lines_service_foreign FOREIGN KEY (service_id, business_id) REFERENCES services(id, business_id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX customer_order_lines_order_index ON customer_order_lines (customer_order_id)');
            // Lines are replaced while the order is a quotation (the app enforces when).
            $this->secure($db, 'customer_order_lines', 'SELECT, INSERT, DELETE', [
                "CREATE POLICY customer_order_lines_select ON customer_order_lines FOR SELECT USING ({$anyBase})",
                "CREATE POLICY customer_order_lines_insert ON customer_order_lines FOR INSERT WITH CHECK ({$anyBase})",
                "CREATE POLICY customer_order_lines_delete ON customer_order_lines FOR DELETE USING ({$anyBase})",
            ]);

            $db->statement("
                CREATE TABLE order_payments (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    customer_order_id bigint NOT NULL,
                    location_id bigint NOT NULL,
                    kind varchar(8) NOT NULL,
                    amount numeric(14,2) NOT NULL,
                    payment_method varchar(50) NOT NULL,
                    paid_on date NOT NULL,
                    received_by bigint NOT NULL,
                    voided_at timestamp(0) without time zone NULL,
                    voided_by bigint NULL,
                    void_reason varchar(255) NULL,
                    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT order_payments_kind_check CHECK ((kind = 'payment' AND amount > 0) OR (kind = 'refund' AND amount < 0)),
                    CONSTRAINT order_payments_void_check CHECK ((voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL)),
                    CONSTRAINT order_payments_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT order_payments_order_foreign FOREIGN KEY (customer_order_id, business_id) REFERENCES customer_orders(id, business_id) ON DELETE RESTRICT,
                    CONSTRAINT order_payments_location_foreign FOREIGN KEY (location_id, business_id) REFERENCES locations(id, business_id) ON DELETE RESTRICT,
                    {$user('order_payments', 'received_by', 'RESTRICT')},
                    {$user('order_payments', 'voided_by', 'RESTRICT')}
                )
            ");
            $db->statement('CREATE INDEX order_payments_order_index ON order_payments (customer_order_id)');
            $db->statement('CREATE INDEX order_payments_day_index ON order_payments (business_id, paid_on, location_id)');
            // Payments are recorded by any base; only the admin base voids (the one allowed change).
            $this->secure($db, 'order_payments', 'SELECT, INSERT, UPDATE', [
                "CREATE POLICY order_payments_select ON order_payments FOR SELECT USING ({$anyBase})",
                "CREATE POLICY order_payments_insert ON order_payments FOR INSERT WITH CHECK ({$anyBase})",
                "CREATE POLICY order_payments_update ON order_payments FOR UPDATE USING ({$admin})",
            ]);

            $db->statement('ALTER TABLE sales ADD COLUMN customer_order_id bigint NULL');
            $db->statement('ALTER TABLE sales ADD CONSTRAINT sales_customer_order_id_foreign FOREIGN KEY (customer_order_id, business_id) REFERENCES customer_orders(id, business_id) ON DELETE RESTRICT');
            $db->statement('CREATE INDEX sales_customer_order_id_index ON sales (customer_order_id)');

            $this->builtinGrant($db, true);
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $db->statement('ALTER TABLE customer_orders NO FORCE ROW LEVEL SECURITY');
            $n = $db->table('customer_orders')->count();
            if ($n > 0) {
                throw new RuntimeException("Customer orders migration (down) stopped before any change. {$n} orders exist.");
            }
            $this->builtinGrant($db, false);
            $db->statement('ALTER TABLE sales DROP CONSTRAINT sales_customer_order_id_foreign');
            $db->statement('DROP INDEX sales_customer_order_id_index');
            $db->statement('ALTER TABLE sales DROP COLUMN customer_order_id');
            $db->statement('DROP TABLE order_payments');
            $db->statement('DROP TABLE customer_order_lines');
            $db->statement('DROP TABLE customer_orders');
        });
    }
};
