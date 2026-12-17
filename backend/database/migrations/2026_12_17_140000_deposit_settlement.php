<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SRS decision 8: rental_agreements records how the security deposit was settled when the agreement
 * ended: refunded and deducted amounts (summing to the deposit), the reason for a deduction, the date,
 * who and when. All empty until settled; settled once. Additive.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const COLUMNS = ['deposit_refunded', 'deposit_deducted', 'deposit_settlement_reason', 'deposit_settled_on', 'deposit_settled_by', 'deposit_settled_at'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'rental_agreements' AND column_name = 'deposit_refunded'") !== null) {
                throw new RuntimeException('Deposit settlement migration (up) stopped before any change. The columns already exist.');
            }
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN deposit_refunded numeric(18,2) NULL');
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN deposit_deducted numeric(18,2) NULL');
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN deposit_settlement_reason text NULL');
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN deposit_settled_on date NULL');
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN deposit_settled_by bigint NULL');
            $db->statement('ALTER TABLE rental_agreements ADD COLUMN deposit_settled_at timestamp(0) without time zone NULL');
            // Either nothing is set, or the whole settlement is, adding up to the deposit; a deduction has a reason.
            $db->statement("ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_deposit_settlement_check CHECK (
                (deposit_settled_on IS NULL AND deposit_refunded IS NULL AND deposit_deducted IS NULL AND deposit_settled_at IS NULL)
                OR (deposit_settled_on IS NOT NULL AND deposit_settled_at IS NOT NULL
                    AND deposit_refunded >= 0 AND deposit_deducted >= 0
                    AND deposit_refunded + deposit_deducted = deposit_amount
                    AND (deposit_deducted = 0 OR deposit_settlement_reason IS NOT NULL)))");
            $db->statement('ALTER TABLE rental_agreements ADD CONSTRAINT rental_agreements_deposit_settled_by_foreign FOREIGN KEY (deposit_settled_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (deposit_settled_by)');
            $db->statement('CREATE INDEX rental_agreements_deposit_settled_by_index ON rental_agreements (deposit_settled_by)');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $n = $db->table('rental_agreements')->whereNotNull('deposit_settled_on')->count();
            if ($n > 0) {
                throw new RuntimeException("Deposit settlement migration (down) stopped before any change. {$n} deposits are settled.");
            }
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_deposit_settled_by_foreign');
            $db->statement('ALTER TABLE rental_agreements DROP CONSTRAINT rental_agreements_deposit_settlement_check');
            foreach (array_reverse(self::COLUMNS) as $column) {
                $db->statement("ALTER TABLE rental_agreements DROP COLUMN {$column}");
            }
        });
    }
};
