<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A purchase received into a shop by an admin or store keeper (with the distribution module) is
 * recorded into the store and sent on as a pending distribution the shop's seller confirms.
 * distributions.purchase_id links that distribution back to its purchase, so purchase
 * corrections can wait while it is still pending.
 *
 * Preflight-before-change: up() and down() check everything they depend on before the first
 * statement, and run in one transaction.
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
            $problems = [];

            if ($db->getSchemaBuilder()->hasColumn('distributions', 'purchase_id')) {
                $problems[] = 'distributions.purchase_id already exists.';
            }
            if (! $db->getSchemaBuilder()->hasColumn('distributions', 'business_id')) {
                $problems[] = 'distributions.business_id is missing (tenant migration not applied).';
            }
            if (! $db->selectOne("SELECT 1 AS x FROM pg_constraint WHERE conname = 'purchases_id_business_id_unique' AND conrelid = 'public.purchases'::regclass")) {
                $problems[] = 'Expected unique constraint purchases_id_business_id_unique on purchases; none found.';
            }
            $this->stopIf($problems, 'up');

            $db->statement('ALTER TABLE distributions ADD COLUMN purchase_id bigint NULL');
            $db->statement('ALTER TABLE distributions ADD CONSTRAINT distributions_purchase_id_foreign FOREIGN KEY (purchase_id, business_id) REFERENCES purchases(id, business_id) ON DELETE RESTRICT');
            $db->statement('CREATE INDEX distributions_purchase_id_index ON distributions (purchase_id)');
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $linked = $db->table('distributions')->whereNotNull('purchase_id')->count();
            $this->stopIf($linked > 0 ? ["{$linked} distribution(s) are linked to a purchase."] : [], 'down');

            $db->statement('ALTER TABLE distributions DROP CONSTRAINT IF EXISTS distributions_purchase_id_foreign');
            $db->statement('DROP INDEX IF EXISTS distributions_purchase_id_index');
            $db->statement('ALTER TABLE distributions DROP COLUMN purchase_id');
        });
    }

    private function stopIf(array $problems, string $direction): void
    {
        if ($problems !== []) {
            throw new RuntimeException("Distribution purchase link migration ({$direction}) stopped before any change. ".implode(' ', $problems));
        }
    }
};
