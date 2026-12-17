<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An agreement entered by mistake can be cancelled: status `cancelled`, with who, when and why. It
 * keeps its dates (an active one keeps no end date). The one-agreement-per-assignment rule skips
 * cancelled agreements, so the assignment can take the right one. Additive; nothing existing changes.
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
            if ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'rental_agreements' AND column_name = 'cancelled_at'") !== null) {
                throw new RuntimeException('Cancel agreements migration (up) stopped before any change. The columns already exist.');
            }
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN cancelled_at timestamp(0) without time zone NULL');
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN cancelled_by bigint NULL');
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN cancel_reason text NULL');

            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_status_check');
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_status_check CHECK (status::text = ANY (ARRAY['active'::text, 'ended'::text, 'completed'::text, 'cancelled'::text]))");
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_status_ends_on_check');
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_status_ends_on_check CHECK (status = 'cancelled' OR ((status = 'active') = (ends_on IS NULL)))");
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_cancel_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL AND cancel_reason IS NOT NULL))");
            $db->statement('ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_cancelled_by_foreign FOREIGN KEY (cancelled_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (cancelled_by)');
            $db->statement('CREATE INDEX rental_agreements_cancelled_by_index ON rental_agreements (cancelled_by)');

            // One agreement per assignment, not counting cancelled ones.
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_assignment_unique');
            $db->statement("CREATE UNIQUE INDEX rental_agreements_assignment_unique ON rental_agreements (business_id, vehicle_assignment_id) WHERE status <> 'cancelled'");
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $n = $db->table('rental_agreements')->where('status', 'cancelled')->count();
            if ($n > 0) {
                throw new RuntimeException("Cancel agreements migration (down) stopped before any change. {$n} agreements are cancelled.");
            }
            $db->statement('DROP INDEX rental_agreements_assignment_unique');
            $db->statement('ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_assignment_unique UNIQUE (business_id, vehicle_assignment_id)');
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_cancelled_by_foreign');
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_cancel_check');
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_status_ends_on_check');
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_status_ends_on_check CHECK ((status = 'active') = (ends_on IS NULL))");
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_status_check');
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_status_check CHECK (status::text = ANY (ARRAY['active'::text, 'ended'::text, 'completed'::text]))");
            foreach (['cancel_reason', 'cancelled_by', 'cancelled_at'] as $column) {
                $db->statement("ALTER TABLE rental_agreements DROP COLUMN {$column}");
            }
        });
    }
};
