<?php

use App\Support\Tenancy\MultiTenantMigrationChecks as Checks;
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

    /**
     * [constraint, child table, child column, parent table, ON DELETE action].
     * The list lives in MultiTenantMigrationChecks::TENANT_FKS (shared with the preflight);
     * up() verifies the live FKs match it before changing anything, and down() restores exactly that.
     */
    private const FKS = Checks::TENANT_FKS;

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
     * because down() could not restore them faithfully. Same check as the preflight.
     */
    private function assertSchemaMatches(): void
    {
        Checks::assertNoProblems(Checks::tenantForeignKeyProblems($this->db()), Checks::TENANT_FKS_HEADER);
    }
};
