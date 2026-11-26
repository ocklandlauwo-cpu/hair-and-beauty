<?php

use App\Support\Tenancy\MultiTenantMigrationChecks as Checks;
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

    /**
     * [constraint, child table, child column, ON DELETE action].
     * The list lives in MultiTenantMigrationChecks::USER_FKS (shared with the preflight);
     * up() verifies the live FKs match it before changing anything, and down() restores exactly that.
     */
    private const FKS = Checks::USER_FKS;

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
     * list, because down() could not restore them faithfully. Same check as the preflight.
     */
    private function assertSchemaMatches(): void
    {
        Checks::assertNoProblems(Checks::userForeignKeyProblems($this->db()), Checks::USER_FKS_HEADER);
    }
};
