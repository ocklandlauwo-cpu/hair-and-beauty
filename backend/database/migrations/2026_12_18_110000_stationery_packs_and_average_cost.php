<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery stage 2: products gain an optional pack (name, size in base units, price), brand,
 * specification, size and usage, and a weighted-average cost per base unit. For stationery
 * businesses a trigger on purchase_items keeps that average up to date. A pack price must divide
 * into a whole-cent unit price, so sales stay exact. Additive; retail and vehicle are unchanged.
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
            if ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'products' AND column_name = 'avg_cost'") !== null) {
                throw new RuntimeException('Stationery packs migration (up) stopped before any change. products.avg_cost already exists.');
            }
            $db->statement('ALTER TABLE products ADD COLUMN pack_name varchar(30) NULL');
            $db->statement('ALTER TABLE products ADD COLUMN pack_size integer NULL');
            $db->statement('ALTER TABLE products ADD COLUMN pack_price numeric(12,2) NULL');
            $db->statement('ALTER TABLE products ADD COLUMN brand varchar(60) NULL');
            $db->statement('ALTER TABLE products ADD COLUMN specification varchar(100) NULL');
            $db->statement('ALTER TABLE products ADD COLUMN size varchar(30) NULL');
            $db->statement("ALTER TABLE products ADD COLUMN usage varchar(10) NOT NULL DEFAULT 'both'");
            $db->statement('ALTER TABLE products ADD COLUMN avg_cost numeric(14,4) NOT NULL DEFAULT 0');
            $db->statement("ALTER TABLE products ADD CONSTRAINT products_usage_check CHECK (usage::text = ANY (ARRAY['sale'::text, 'service'::text, 'both'::text]))");
            $db->statement('ALTER TABLE products ADD CONSTRAINT products_pack_check CHECK (
                (pack_name IS NULL AND pack_size IS NULL AND pack_price IS NULL)
                OR (pack_name IS NOT NULL AND pack_size >= 2 AND pack_price >= 0 AND mod(pack_price * 100, pack_size) = 0))');
            // Existing products start their average at their latest cost.
            $db->statement('UPDATE products SET avg_cost = latest_cost');

            // Weighted average for stationery businesses: (stock × average + quantity × cost) ÷ (stock + quantity),
            // with the stock counted before this purchase line (its stock movement is written after it).
            $db->unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION fn_update_product_avg_cost() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path TO 'public' AS $$
                DECLARE
                    v_type text;
                    v_stock numeric;
                    v_avg numeric;
                BEGIN
                    SELECT business_type INTO v_type FROM businesses WHERE id = NEW.business_id;
                    IF v_type IS DISTINCT FROM 'stationery' OR NEW.quantity <= 0 THEN
                        RETURN NEW;
                    END IF;
                    SELECT GREATEST(COALESCE(SUM(quantity), 0), 0) INTO v_stock
                        FROM stock_movements WHERE product_id = NEW.product_id AND business_id = NEW.business_id;
                    SELECT avg_cost INTO v_avg FROM products WHERE id = NEW.product_id AND business_id = NEW.business_id;
                    UPDATE products
                        SET avg_cost = round((v_stock * COALESCE(v_avg, 0) + NEW.quantity * NEW.unit_cost) / (v_stock + NEW.quantity), 4)
                        WHERE id = NEW.product_id AND business_id = NEW.business_id;
                    RETURN NEW;
                END;
                $$;
                SQL);
            $db->statement('CREATE TRIGGER trg_update_avg_cost AFTER INSERT ON purchase_items FOR EACH ROW EXECUTE FUNCTION fn_update_product_avg_cost()');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement('DROP TRIGGER IF EXISTS trg_update_avg_cost ON purchase_items');
            $db->statement('DROP FUNCTION IF EXISTS fn_update_product_avg_cost()');
            $db->statement('ALTER TABLE products DROP CONSTRAINT products_pack_check');
            $db->statement('ALTER TABLE products DROP CONSTRAINT products_usage_check');
            foreach (['avg_cost', 'usage', 'size', 'specification', 'brand', 'pack_price', 'pack_size', 'pack_name'] as $column) {
                $db->statement("ALTER TABLE products DROP COLUMN {$column}");
            }
        });
    }
};
