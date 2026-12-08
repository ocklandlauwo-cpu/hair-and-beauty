<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    /** table => columns converted between integer and numeric(12,3). */
    private const QUANTITY_COLUMNS = [
        'purchase_items' => ['quantity'],
        'stock_movements' => ['quantity'],
        'distribution_items' => ['quantity_sent', 'quantity_received'],
        'sale_items' => ['quantity'],
        'saloon_sales' => ['product_quantity'],
        'products' => ['wholesale_threshold'],
    ];

    private const VIEWS = ['v_current_stock', 'v_expiry_alerts', 'v_low_stock_alerts'];

    public function up(): void
    {
        DB::transaction(function () {
            // Fail the deploy cleanly if a long query holds a table, rather than queueing requests behind the ACCESS EXCLUSIVE lock.
            DB::statement("SET LOCAL lock_timeout = '10s'");
            $grants = $this->captureGrants();
            $this->dropViewsAndFunction();

            DB::statement("ALTER TABLE products ADD COLUMN measure VARCHAR(10) NOT NULL DEFAULT 'piece'");
            DB::statement("ALTER TABLE products ADD CONSTRAINT products_measure_check CHECK (measure IN ('piece','kg','litre','metre'))");

            foreach (self::QUANTITY_COLUMNS as $table => $columns) {
                foreach ($columns as $column) {
                    DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE NUMERIC(12,3)");
                }
            }

            $this->createFunctionAndViews(decimal: true);
            $this->replayGrants($grants);
        });
    }

    public function down(): void
    {
        foreach (self::QUANTITY_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $has = DB::selectOne("SELECT EXISTS (SELECT 1 FROM {$table} WHERE {$column} <> trunc({$column})) AS x")->x;
                if ($has) {
                    throw new RuntimeException("Cannot restore integer quantities: {$table}.{$column} has decimal values.");
                }
            }
        }

        DB::transaction(function () {
            $grants = $this->captureGrants();
            $this->dropViewsAndFunction();

            foreach (self::QUANTITY_COLUMNS as $table => $columns) {
                foreach ($columns as $column) {
                    DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE INTEGER USING {$column}::INTEGER");
                }
            }

            DB::statement('ALTER TABLE products DROP CONSTRAINT products_measure_check');
            DB::statement('ALTER TABLE products DROP COLUMN measure');

            $this->createFunctionAndViews(decimal: false);
            $this->replayGrants($grants);
        });
    }

    private function captureGrants(): array
    {
        return DB::select(
            "SELECT table_name, grantee, privilege_type FROM information_schema.role_table_grants
             WHERE table_schema = 'public' AND table_name IN ('v_current_stock','v_expiry_alerts','v_low_stock_alerts')
               AND grantee <> current_user AND grantee <> 'PUBLIC'"
        );
    }

    private function replayGrants(array $grants): void
    {
        foreach ($grants as $g) {
            DB::statement(sprintf('GRANT %s ON %s TO "%s"', $g->privilege_type, $g->table_name, $g->grantee));
        }
    }

    private function dropViewsAndFunction(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_low_stock_alerts');
        DB::statement('DROP VIEW IF EXISTS v_expiry_alerts');
        DB::statement('DROP VIEW IF EXISTS v_current_stock');
        DB::statement('DROP FUNCTION IF EXISTS fn_get_stock(bigint, bigint)');
    }

    private function createFunctionAndViews(bool $decimal): void
    {
        $type = $decimal ? 'NUMERIC(12,3)' : 'INTEGER';
        $returns = $decimal ? 'NUMERIC' : 'INTEGER';
        $measureSelect = $decimal ? "\n                p.measure," : '';
        $measureGroup = $decimal ? ', p.measure' : '';

        DB::statement("
            CREATE FUNCTION fn_get_stock(p_product_id BIGINT, p_location_id BIGINT)
            RETURNS {$returns}
            LANGUAGE sql STABLE AS \$\$
                SELECT COALESCE(SUM(quantity), 0)::{$type}
                FROM stock_movements
                WHERE product_id = p_product_id
                  AND location_id = p_location_id;
            \$\$
        ");

        DB::statement("
            CREATE VIEW v_current_stock
            WITH (security_invoker = true) AS
            SELECT
                p.id              AS product_id,
                p.name            AS product_name,
                p.sku,
                p.unit,{$measureSelect}
                p.latest_cost,
                p.wholesale_price,
                p.retail_price,
                p.wholesale_threshold,
                l.id              AS location_id,
                l.name            AS location_name,
                l.type            AS location_type,
                COALESCE(SUM(sm.quantity), 0)::{$type} AS current_stock
            FROM products p
            CROSS JOIN locations l
            LEFT JOIN stock_movements sm
                ON sm.product_id = p.id AND sm.location_id = l.id
            WHERE p.is_active = true AND l.is_active = true
            GROUP BY p.id, p.name, p.sku, p.unit{$measureGroup}, p.latest_cost,
                     p.wholesale_price, p.retail_price, p.wholesale_threshold,
                     l.id, l.name, l.type
        ");

        DB::statement("
            CREATE VIEW v_expiry_alerts
            WITH (security_invoker = true) AS
            SELECT
                b.id             AS batch_id,
                b.product_id,
                p.name           AS product_name,
                b.batch_number,
                b.expiry_date,
                (b.expiry_date - CURRENT_DATE) AS days_until_expiry
            FROM batches b
            JOIN products p ON p.id = b.product_id
            WHERE b.expiry_date IS NOT NULL
              AND b.expiry_date > CURRENT_DATE
              AND b.expiry_date <= CURRENT_DATE + INTERVAL '60 days'
              AND p.is_active = true
        ");

        DB::statement("
            CREATE VIEW v_low_stock_alerts
            WITH (security_invoker = true) AS
            WITH avg_sales AS (
                SELECT si.product_id, s.location_id,
                       SUM(si.quantity)::NUMERIC / 90 AS avg_daily
                FROM sale_items si
                JOIN sales s ON s.id = si.sale_id
                WHERE s.sale_date >= CURRENT_DATE - 90
                  AND s.is_reverted = false
                GROUP BY si.product_id, s.location_id
            )
            SELECT
                cs.product_id,
                cs.product_name,
                cs.location_id,
                cs.location_name,
                cs.location_type,
                cs.current_stock,
                ROUND(COALESCE(av.avg_daily, 0), 2) AS avg_daily_sales,
                CASE
                    WHEN COALESCE(av.avg_daily, 0) = 0 THEN NULL::INTEGER
                    ELSE (cs.current_stock::NUMERIC / av.avg_daily)::INTEGER
                END AS days_of_cover
            FROM v_current_stock cs
            LEFT JOIN avg_sales av ON av.product_id = cs.product_id AND av.location_id = cs.location_id
            WHERE COALESCE(av.avg_daily, 0) > 0
              AND (cs.current_stock::NUMERIC / av.avg_daily) <= 30
        ");
    }
};
