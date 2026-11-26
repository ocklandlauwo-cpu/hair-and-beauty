<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * users.location_id becomes (location_id, business_id) -> locations(id, business_id), so a
 * user can only be assigned to a location of their own business. Same pattern as 090150/090210.
 *
 * MATCH SIMPLE: if either column is NULL the check is skipped, so a super admin
 * (business_id NULL, location_id NULL) is unaffected. ON DELETE SET NULL is narrowed to
 * location_id so deleting a location never clears a user's business.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const NAME = 'users_location_id_foreign';

    private const ORIGINAL = 'FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE SET NULL';

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $this->assertSchemaMatches();

            $db->statement('ALTER TABLE users DROP CONSTRAINT '.self::NAME);
            $db->statement('ALTER TABLE users ADD CONSTRAINT '.self::NAME.' FOREIGN KEY (location_id, business_id) REFERENCES locations(id, business_id) ON DELETE SET NULL (location_id)');
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS '.self::NAME);
            $db->statement('ALTER TABLE users ADD CONSTRAINT '.self::NAME.' '.self::ORIGINAL);
        });
    }

    /**
     * Refuse to run unless users has exactly the one expected FK to a tenant table,
     * because down() restores exactly that.
     */
    private function assertSchemaMatches(): void
    {
        $live = collect($this->db()->select("
            SELECT conname, pg_get_constraintdef(oid) AS def
            FROM pg_constraint
            WHERE contype = 'f'
              AND conrelid = 'public.users'::regclass
              AND confrelid <> 'public.businesses'::regclass
        "))->pluck('def', 'conname');

        if ($live->all() !== [self::NAME => self::ORIGINAL]) {
            throw new RuntimeException('Foreign keys from users differ from what this migration expects: '
                .$live->map(fn ($def, $name) => "{$name} [{$def}]")->implode('; '));
        }
    }
};
