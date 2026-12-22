<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery Phase 2, stage P2-5: bulk and customer prices.
 *
 * - service_price_tiers: a service's price from a quantity up (the service's own price is 1+).
 * - customer_prices: a fixed price for one client on a service, or on a product per single unit.
 *
 * A sale or order line takes the lowest of the normal price, the tier for its quantity and the
 * client's price (App\Support\PriceBook). Every base reads (sellers sell at these prices); writes
 * are admin base (services.manage / products.set_prices, checked in the app).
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

    private function secure(Connection $db, string $table): void
    {
        $expr = self::CURRENT_BUSINESS;
        $anyBase = "current_setting('app.role', true) = ANY (ARRAY['admin'::text, 'store_keeper'::text, 'seller'::text])";
        $admin = "current_setting('app.role', true) = 'admin'";
        $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
        $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
        $db->statement("CREATE POLICY {$table}_select ON {$table} FOR SELECT USING ({$anyBase})");
        $db->statement("CREATE POLICY {$table}_insert ON {$table} FOR INSERT WITH CHECK ({$admin})");
        $db->statement("CREATE POLICY {$table}_update ON {$table} FOR UPDATE USING ({$admin})");
        $db->statement("CREATE POLICY {$table}_delete ON {$table} FOR DELETE USING ({$admin})");
        $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$role}");
        $db->statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$role}");
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            foreach (['service_price_tiers', 'customer_prices'] as $table) {
                if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                    throw new RuntimeException("Price tiers migration (up) stopped before any change. {$table} already exists.");
                }
            }
            $expr = self::CURRENT_BUSINESS;

            $db->statement("
                CREATE TABLE service_price_tiers (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    service_id bigint NOT NULL,
                    min_quantity integer NOT NULL,
                    price numeric(12,2) NOT NULL,
                    CONSTRAINT service_price_tiers_values_check CHECK (min_quantity >= 2 AND price >= 0),
                    CONSTRAINT service_price_tiers_unique UNIQUE (service_id, min_quantity),
                    CONSTRAINT service_price_tiers_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT service_price_tiers_service_foreign FOREIGN KEY (service_id, business_id) REFERENCES services(id, business_id) ON DELETE CASCADE
                )
            ");
            $this->secure($db, 'service_price_tiers');

            $db->statement("
                CREATE TABLE customer_prices (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    client_id bigint NOT NULL,
                    product_id bigint NULL,
                    service_id bigint NULL,
                    price numeric(12,2) NOT NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT customer_prices_kind_check CHECK ((product_id IS NULL) <> (service_id IS NULL)),
                    CONSTRAINT customer_prices_price_check CHECK (price >= 0),
                    CONSTRAINT customer_prices_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT customer_prices_client_foreign FOREIGN KEY (client_id, business_id) REFERENCES clients(id, business_id) ON DELETE CASCADE,
                    CONSTRAINT customer_prices_product_foreign FOREIGN KEY (product_id, business_id) REFERENCES products(id, business_id) ON DELETE CASCADE,
                    CONSTRAINT customer_prices_service_foreign FOREIGN KEY (service_id, business_id) REFERENCES services(id, business_id) ON DELETE CASCADE
                )
            ");
            $db->statement('CREATE UNIQUE INDEX customer_prices_client_product_unique ON customer_prices (client_id, product_id) WHERE product_id IS NOT NULL');
            $db->statement('CREATE UNIQUE INDEX customer_prices_client_service_unique ON customer_prices (client_id, service_id) WHERE service_id IS NOT NULL');
            $this->secure($db, 'customer_prices');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $db->statement('DROP TABLE customer_prices');
            $db->statement('DROP TABLE service_price_tiers');
        });
    }
};
