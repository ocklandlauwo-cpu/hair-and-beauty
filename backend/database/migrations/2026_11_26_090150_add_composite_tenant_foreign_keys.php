<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Foreign key checks ignore RLS, so a single-column FK lets a row in one business
 * reference another business's row (e.g. a sale at another business's location).
 * Every FK between two tenant tables becomes (col, business_id) -> parent(id, business_id),
 * which forces parent and child to belong to the same business.
 *
 * MATCH SIMPLE (the default) keeps nullable FKs optional: a NULL child column passes.
 * ON DELETE SET NULL is narrowed to the child column, because nulling business_id
 * would violate NOT NULL.
 *
 * References to users are unchanged: users is not tenant-scoped (super admin has no business).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const TENANT_TABLES = [
        'locations', 'categories', 'products', 'batches', 'purchases', 'purchase_items',
        'stock_movements', 'distributions', 'distribution_items', 'clients', 'sales',
        'sale_items', 'reconciliations', 'expenses', 'attendance', 'news', 'asked_products',
        'providers', 'saloon_services', 'saloon_sales', 'saloon_tools', 'bank_deposits',
        'bank_withdrawals',
    ];

    /**
     * [constraint, child table, child column, parent table, ON DELETE action]
     * Discovered from pg_constraint on 2026-11-26. All originals have the form
     * "FOREIGN KEY (<col>) REFERENCES <parent>(id) ON DELETE <action>"; up() verifies this
     * before changing anything, and down() restores exactly that.
     */
    private const FKS = [
        ['asked_products_location_id_foreign', 'asked_products', 'location_id', 'locations', 'RESTRICT'],
        ['attendance_location_id_foreign', 'attendance', 'location_id', 'locations', 'RESTRICT'],
        ['bank_deposits_location_id_foreign', 'bank_deposits', 'location_id', 'locations', 'RESTRICT'],
        ['batches_product_id_foreign', 'batches', 'product_id', 'products', 'CASCADE'],
        ['clients_location_id_foreign', 'clients', 'location_id', 'locations', 'RESTRICT'],
        ['distribution_items_batch_id_foreign', 'distribution_items', 'batch_id', 'batches', 'SET NULL'],
        ['distribution_items_distribution_id_foreign', 'distribution_items', 'distribution_id', 'distributions', 'CASCADE'],
        ['distribution_items_product_id_foreign', 'distribution_items', 'product_id', 'products', 'RESTRICT'],
        ['distributions_from_location_id_foreign', 'distributions', 'from_location_id', 'locations', 'RESTRICT'],
        ['distributions_to_location_id_foreign', 'distributions', 'to_location_id', 'locations', 'RESTRICT'],
        ['expenses_location_id_foreign', 'expenses', 'location_id', 'locations', 'RESTRICT'],
        ['products_category_id_foreign', 'products', 'category_id', 'categories', 'RESTRICT'],
        ['purchase_items_batch_id_foreign', 'purchase_items', 'batch_id', 'batches', 'SET NULL'],
        ['purchase_items_product_id_foreign', 'purchase_items', 'product_id', 'products', 'RESTRICT'],
        ['purchase_items_purchase_id_foreign', 'purchase_items', 'purchase_id', 'purchases', 'CASCADE'],
        ['reconciliations_location_id_foreign', 'reconciliations', 'location_id', 'locations', 'RESTRICT'],
        ['sale_items_batch_id_foreign', 'sale_items', 'batch_id', 'batches', 'SET NULL'],
        ['sale_items_product_id_foreign', 'sale_items', 'product_id', 'products', 'RESTRICT'],
        ['sale_items_sale_id_foreign', 'sale_items', 'sale_id', 'sales', 'CASCADE'],
        ['sales_client_id_foreign', 'sales', 'client_id', 'clients', 'SET NULL'],
        ['sales_location_id_foreign', 'sales', 'location_id', 'locations', 'RESTRICT'],
        ['saloon_sales_location_id_foreign', 'saloon_sales', 'location_id', 'locations', 'RESTRICT'],
        ['saloon_sales_product_id_foreign', 'saloon_sales', 'product_id', 'products', 'SET NULL'],
        ['saloon_sales_provider_id_foreign', 'saloon_sales', 'provider_id', 'providers', 'RESTRICT'],
        ['saloon_sales_saloon_service_id_foreign', 'saloon_sales', 'saloon_service_id', 'saloon_services', 'RESTRICT'],
        ['saloon_tools_location_id_foreign', 'saloon_tools', 'location_id', 'locations', 'RESTRICT'],
        ['stock_movements_batch_id_foreign', 'stock_movements', 'batch_id', 'batches', 'SET NULL'],
        ['stock_movements_location_id_foreign', 'stock_movements', 'location_id', 'locations', 'RESTRICT'],
        ['stock_movements_product_id_foreign', 'stock_movements', 'product_id', 'products', 'RESTRICT'],
    ];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private function parents(): array
    {
        return array_values(array_unique(array_column(self::FKS, 3)));
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $this->assertSchemaMatches();

            foreach ($this->parents() as $p) {
                $db->statement("ALTER TABLE {$p} ADD CONSTRAINT {$p}_id_business_id_unique UNIQUE (id, business_id)");
            }

            foreach (self::FKS as [$name, $child, $col, $parent, $onDelete]) {
                $action = $onDelete === 'SET NULL' ? "SET NULL ({$col})" : $onDelete;
                // Same name as before, so Laravel's dropForeign([...]) conventions keep working.
                $db->statement("ALTER TABLE {$child} DROP CONSTRAINT {$name}");
                $db->statement("ALTER TABLE {$child} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}, business_id) REFERENCES {$parent}(id, business_id) ON DELETE {$action}");
            }
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            foreach (array_reverse(self::FKS) as [$name, $child, $col, $parent, $onDelete]) {
                $db->statement("ALTER TABLE {$child} DROP CONSTRAINT IF EXISTS {$name}");
                $db->statement("ALTER TABLE {$child} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}) REFERENCES {$parent}(id) ON DELETE {$onDelete}");
            }

            foreach (array_reverse($this->parents()) as $p) {
                $db->statement("ALTER TABLE {$p} DROP CONSTRAINT IF EXISTS {$p}_id_business_id_unique");
            }
        });
    }

    /**
     * Refuse to run if the live FKs between tenant tables differ from the hard-coded list,
     * because down() could not restore them faithfully.
     */
    private function assertSchemaMatches(): void
    {
        $tenant = "'".implode("','", self::TENANT_TABLES)."'";
        $live = collect($this->db()->select("
            SELECT conname, pg_get_constraintdef(oid) AS def
            FROM pg_constraint
            WHERE contype = 'f'
              AND connamespace = 'public'::regnamespace
              AND conrelid::regclass::text IN ({$tenant})
              AND confrelid::regclass::text IN ({$tenant})
        "))->pluck('def', 'conname');

        $expected = collect(self::FKS)->mapWithKeys(fn ($fk) => [
            $fk[0] => "FOREIGN KEY ({$fk[2]}) REFERENCES {$fk[3]}(id) ON DELETE {$fk[4]}",
        ]);

        $problems = [];
        foreach ($expected as $name => $def) {
            if (($live[$name] ?? null) !== $def) {
                $problems[] = "{$name}: expected [{$def}], found [".($live[$name] ?? 'missing').']';
            }
        }
        foreach ($live->keys()->diff($expected->keys()) as $extra) {
            $problems[] = "{$extra}: not in the migration's list [{$live[$extra]}]";
        }

        if ($problems !== []) {
            throw new RuntimeException("Tenant foreign keys differ from what this migration expects:\n".implode("\n", $problems));
        }
    }
};
