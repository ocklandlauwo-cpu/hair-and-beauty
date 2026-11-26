<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Multi-tenant isolation: every tenant table gets business_id (backfilled to
 * business 1, Hair & Beauty) and a RESTRICTIVE RLS policy that ANDs with the
 * existing permissive role/location policies.
 *
 * New rows take business_id from the app.business_id session variable, so rows
 * written by triggers or SECURITY DEFINER functions inherit the caller's business.
 * Unset and '' both mean "no business": such sessions see and may write nothing.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const TABLES = [
        'locations', 'categories', 'products', 'batches', 'purchases', 'purchase_items',
        'stock_movements', 'distributions', 'distribution_items', 'clients', 'sales',
        'sale_items', 'reconciliations', 'expenses', 'attendance', 'news', 'asked_products',
        'providers', 'saloon_services', 'saloon_sales', 'saloon_tools', 'bank_deposits',
        'bank_withdrawals',
    ];

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    /** [table, original column, new composite unique name] */
    private const UNIQUES = [
        ['categories', 'name', 'categories_business_id_name_unique'],
        ['products', 'sku', 'products_business_id_sku_unique'],
    ];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $expr = self::CURRENT_BUSINESS;

            foreach (self::TABLES as $t) {
                // Adding the column with a constant default backfills every existing row
                // to business 1 as a metadata-only change. An UPDATE would fire the
                // immutable-ledger triggers on stock_movements, sale_items and attendance.
                $db->statement("ALTER TABLE {$t} ADD COLUMN business_id bigint DEFAULT 1");
                $db->statement("ALTER TABLE {$t} ALTER COLUMN business_id SET DEFAULT {$expr}");
                $db->statement("ALTER TABLE {$t} ALTER COLUMN business_id SET NOT NULL");
                $db->statement("ALTER TABLE {$t} ADD CONSTRAINT {$t}_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id)");
                $db->statement("CREATE INDEX {$t}_business_id_index ON {$t} (business_id)");
                $db->statement("CREATE POLICY business_isolation ON {$t} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            }

            foreach (self::UNIQUES as [$table, $column, $newName]) {
                $old = $this->singleColumnUnique($table, $column);
                if ($old === null) {
                    throw new RuntimeException("Expected a unique constraint on {$table}({$column}); none found.");
                }
                $db->statement("ALTER TABLE {$table} DROP CONSTRAINT {$old}");
                $db->statement("ALTER TABLE {$table} ADD CONSTRAINT {$newName} UNIQUE (business_id, {$column})");
            }

            // The only SECURITY DEFINER function. It runs as the owner (BYPASSRLS), so pin
            // its write to the inserting row's business: a purchase item that references
            // another business's product id must not touch that product.
            $db->unprepared($this->latestCostFunction('WHERE id = NEW.product_id AND business_id = NEW.business_id'));
        });
    }

    public function down(): void
    {
        // Fails once two businesses share a category name or product SKU (global uniques cannot be restored).
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->unprepared($this->latestCostFunction('WHERE id = NEW.product_id'));

            foreach (array_reverse(self::UNIQUES) as [$table, $column, $newName]) {
                $db->statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$newName}");
                $db->statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_unique UNIQUE ({$column})");
            }

            foreach (array_reverse(self::TABLES) as $t) {
                $db->statement("DROP POLICY IF EXISTS business_isolation ON {$t}");
                $db->statement("DROP INDEX IF EXISTS {$t}_business_id_index");
                $db->statement("ALTER TABLE {$t} DROP CONSTRAINT IF EXISTS {$t}_business_id_foreign");
                $db->statement("ALTER TABLE {$t} DROP COLUMN IF EXISTS business_id");
            }
        });
    }

    private function singleColumnUnique(string $table, string $column): ?string
    {
        $row = $this->db()->selectOne("
            SELECT c.conname
            FROM pg_constraint c
            JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
            WHERE c.contype = 'u'
              AND c.conrelid = ?::regclass
              AND array_length(c.conkey, 1) = 1
              AND a.attname = ?
        ", ["public.{$table}", $column]);

        return $row?->conname;
    }

    /** Body as in 2026_06_26_192435, with only the UPDATE's WHERE clause varying. */
    private function latestCostFunction(string $where): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION fn_update_product_latest_cost()
            RETURNS TRIGGER
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = public
            AS \$\$
            DECLARE
                v_prev_role text;
            BEGIN
                -- Save and temporarily elevate role for the products UPDATE
                v_prev_role := current_setting('app.role', true);
                PERFORM set_config('app.role', 'admin', true);

                UPDATE products SET latest_cost = NEW.unit_cost {$where};

                -- Restore previous role (set_config with is_local=true is already
                -- transaction-local, but this makes intent explicit)
                PERFORM set_config('app.role', COALESCE(NULLIF(v_prev_role, ''), 'guest'), true);

                RETURN NEW;
            END;
            \$\$;
        SQL;
    }
};
