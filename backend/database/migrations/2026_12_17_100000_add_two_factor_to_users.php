<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two-step login: users gain the (encrypted) authenticator secret, the (encrypted) hashed recovery
 * codes, when it was turned on, and the last code step used. Additive; everyone starts with it off.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const COLUMNS = ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_last_step'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $found = $db->select("SELECT column_name FROM information_schema.columns WHERE table_name = 'users' AND column_name LIKE 'two_factor_%'");
            if ($found !== []) {
                throw new RuntimeException('Two-step login migration (up) stopped before any change. users already has two_factor columns.');
            }
            $db->statement('ALTER TABLE users ADD COLUMN two_factor_secret text NULL');
            $db->statement('ALTER TABLE users ADD COLUMN two_factor_recovery_codes text NULL');
            $db->statement('ALTER TABLE users ADD COLUMN two_factor_confirmed_at timestamp(0) without time zone NULL');
            $db->statement('ALTER TABLE users ADD COLUMN two_factor_last_step bigint NULL');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $n = $db->table('users')->whereNotNull('two_factor_confirmed_at')->count();
            if ($n > 0) {
                throw new RuntimeException("Two-step login migration (down) stopped before any change. {$n} users have it turned on.");
            }
            foreach (array_reverse(self::COLUMNS) as $column) {
                $db->statement("ALTER TABLE users DROP COLUMN {$column}");
            }
        });
    }
};
