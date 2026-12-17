<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FR-05 handover: vehicle_assignments gains the mileage and condition at handover (start) and at
 * return (end). All optional; a return reading is never below the handover reading. Additive.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const COLUMNS = ['start_mileage', 'start_condition', 'end_mileage', 'end_condition'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'vehicle_assignments' AND column_name = 'start_mileage'") !== null) {
                throw new RuntimeException('Assignment handover migration (up) stopped before any change. The columns already exist.');
            }
            $db->statement('ALTER TABLE vehicle_assignments ADD COLUMN start_mileage integer NULL');
            $db->statement('ALTER TABLE vehicle_assignments ADD COLUMN start_condition text NULL');
            $db->statement('ALTER TABLE vehicle_assignments ADD COLUMN end_mileage integer NULL');
            $db->statement('ALTER TABLE vehicle_assignments ADD COLUMN end_condition text NULL');
            $db->statement('ALTER TABLE vehicle_assignments ADD CONSTRAINT vehicle_assignments_mileage_check CHECK (
                (start_mileage IS NULL OR start_mileage >= 0)
                AND (end_mileage IS NULL OR end_mileage >= 0)
                AND (start_mileage IS NULL OR end_mileage IS NULL OR end_mileage >= start_mileage))');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $n = $db->table('vehicle_assignments')->where(fn ($q) => $q->whereNotNull('start_mileage')->orWhereNotNull('start_condition')->orWhereNotNull('end_mileage')->orWhereNotNull('end_condition'))->count();
            if ($n > 0) {
                throw new RuntimeException("Assignment handover migration (down) stopped before any change. {$n} assignments hold handover details.");
            }
            $db->statement('ALTER TABLE vehicle_assignments DROP CONSTRAINT vehicle_assignments_mileage_check');
            foreach (array_reverse(self::COLUMNS) as $column) {
                $db->statement("ALTER TABLE vehicle_assignments DROP COLUMN {$column}");
            }
        });
    }
};
