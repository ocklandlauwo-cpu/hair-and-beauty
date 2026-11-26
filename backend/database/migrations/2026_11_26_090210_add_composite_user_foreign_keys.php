<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * users is not RLS-scoped, and FK checks ignore RLS anyway, so a single-column FK lets a
 * tenant row point at another business's user (e.g. a sale "sold by" a user of business B).
 * Every FK from a tenant table to users becomes (col, business_id) -> users(id, business_id).
 *
 * Same pattern as 2026_11_26_090150: MATCH SIMPLE keeps nullable FKs optional, and
 * ON DELETE SET NULL is narrowed to the child column.
 *
 * Consequence (accepted): a tenant row cannot reference the super admin, whose business_id is NULL.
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
     * [constraint, child table, child column, ON DELETE action]
     * Discovered from pg_constraint on 2026-11-26. All originals have the form
     * "FOREIGN KEY (<col>) REFERENCES users(id) ON DELETE <action>"; up() verifies this
     * before changing anything, and down() restores exactly that.
     */
    private const FKS = [
        ['asked_products_created_by_foreign', 'asked_products', 'created_by', 'RESTRICT'],
        ['attendance_user_id_foreign', 'attendance', 'user_id', 'RESTRICT'],
        ['bank_deposits_verified_by_foreign', 'bank_deposits', 'verified_by', 'RESTRICT'],
        ['bank_withdrawals_recorded_by_foreign', 'bank_withdrawals', 'recorded_by', 'RESTRICT'],
        ['distributions_confirmed_by_foreign', 'distributions', 'confirmed_by', 'SET NULL'],
        ['distributions_distributed_by_foreign', 'distributions', 'distributed_by', 'RESTRICT'],
        ['expenses_recorded_by_foreign', 'expenses', 'recorded_by', 'RESTRICT'],
        ['news_created_by_foreign', 'news', 'created_by', 'RESTRICT'],
        ['purchases_purchased_by_foreign', 'purchases', 'purchased_by', 'RESTRICT'],
        ['reconciliations_seller_id_foreign', 'reconciliations', 'seller_id', 'RESTRICT'],
        ['reconciliations_verified_by_foreign', 'reconciliations', 'verified_by', 'SET NULL'],
        ['sales_reverted_by_foreign', 'sales', 'reverted_by', 'SET NULL'],
        ['sales_sold_by_foreign', 'sales', 'sold_by', 'RESTRICT'],
        ['saloon_sales_created_by_foreign', 'saloon_sales', 'created_by', 'RESTRICT'],
        ['saloon_tools_recorded_by_foreign', 'saloon_tools', 'recorded_by', 'RESTRICT'],
        ['stock_movements_performed_by_foreign', 'stock_movements', 'performed_by', 'RESTRICT'],
    ];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $this->assertSchemaMatches();

            $db->statement('ALTER TABLE users ADD CONSTRAINT users_id_business_id_unique UNIQUE (id, business_id)');

            foreach (self::FKS as [$name, $child, $col, $onDelete]) {
                $action = $onDelete === 'SET NULL' ? "SET NULL ({$col})" : $onDelete;
                // Same name as before, so Laravel's dropForeign([...]) conventions keep working.
                $db->statement("ALTER TABLE {$child} DROP CONSTRAINT {$name}");
                $db->statement("ALTER TABLE {$child} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}, business_id) REFERENCES users(id, business_id) ON DELETE {$action}");
            }
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            foreach (array_reverse(self::FKS) as [$name, $child, $col, $onDelete]) {
                $db->statement("ALTER TABLE {$child} DROP CONSTRAINT IF EXISTS {$name}");
                $db->statement("ALTER TABLE {$child} ADD CONSTRAINT {$name} FOREIGN KEY ({$col}) REFERENCES users(id) ON DELETE {$onDelete}");
            }

            $db->statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_id_business_id_unique');
        });
    }

    /**
     * Refuse to run if the live FKs from tenant tables to users differ from the hard-coded
     * list, because down() could not restore them faithfully.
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
              AND confrelid = 'public.users'::regclass
        "))->pluck('def', 'conname');

        $expected = collect(self::FKS)->mapWithKeys(fn ($fk) => [
            $fk[0] => "FOREIGN KEY ({$fk[2]}) REFERENCES users(id) ON DELETE {$fk[3]}",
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
            throw new RuntimeException("Foreign keys to users differ from what this migration expects:\n".implode("\n", $problems));
        }
    }
};
