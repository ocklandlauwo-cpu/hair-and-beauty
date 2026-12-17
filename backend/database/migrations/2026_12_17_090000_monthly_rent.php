<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Monthly rent: rental_terms gains due_day (1-31; the month's last day when past it) and the frequency
 * `monthly`. One check ties the schedule fields to the frequency. Existing daily and weekly terms
 * already meet it; nothing else changes.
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
            $exists = $db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'rental_terms' AND column_name = 'due_day'");
            if ($exists !== null) {
                throw new RuntimeException('Monthly rent migration (up) stopped before any change. rental_terms.due_day already exists.');
            }

            $db->statement('ALTER TABLE rental_terms ADD COLUMN due_day smallint NULL');
            $db->statement('ALTER TABLE rental_terms DROP CONSTRAINT rental_terms_frequency_check');
            $db->statement("ALTER TABLE rental_terms ADD CONSTRAINT rental_terms_frequency_check CHECK (frequency::text = ANY (ARRAY['daily'::text, 'weekly'::text, 'monthly'::text]))");
            $db->statement('ALTER TABLE rental_terms DROP CONSTRAINT rental_terms_due_weekday_check');
            $db->statement("ALTER TABLE rental_terms ADD CONSTRAINT rental_terms_due_weekday_check CHECK (
                (frequency = 'daily' AND due_weekday IS NULL AND due_day IS NULL)
                OR (frequency = 'weekly' AND due_weekday IS NOT NULL AND due_weekday BETWEEN 1 AND 7 AND due_day IS NULL)
                OR (frequency = 'monthly' AND due_day IS NOT NULL AND due_day BETWEEN 1 AND 31 AND due_weekday IS NULL))");
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $n = $db->table('rental_terms')->where('frequency', 'monthly')->count();
            if ($n > 0) {
                throw new RuntimeException("Monthly rent migration (down) stopped before any change. {$n} monthly rent terms exist.");
            }
            $db->statement('ALTER TABLE rental_terms DROP CONSTRAINT rental_terms_due_weekday_check');
            $db->statement("ALTER TABLE rental_terms ADD CONSTRAINT rental_terms_due_weekday_check CHECK ((frequency = 'weekly' AND due_weekday IS NOT NULL AND due_weekday BETWEEN 1 AND 7) OR (frequency = 'daily' AND due_weekday IS NULL))");
            $db->statement('ALTER TABLE rental_terms DROP CONSTRAINT rental_terms_frequency_check');
            $db->statement("ALTER TABLE rental_terms ADD CONSTRAINT rental_terms_frequency_check CHECK (frequency::text = ANY (ARRAY['daily'::text, 'weekly'::text]))");
            $db->statement('ALTER TABLE rental_terms DROP COLUMN due_day');
        });
    }
};
