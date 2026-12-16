<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money put into the bank by hand (owner capital, a loan, a refund...), with the same fields as a
 * withdrawal: amount, date, reason. Counts as Money In next to the verified sales deposits.
 * Admin only, like the other bank tables. Additive.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne('SELECT to_regclass(?) AS r', ['public.bank_manual_deposits'])->r !== null) {
                throw new RuntimeException('bank_manual_deposits migration (up) stopped before any change. The table already exists.');
            }

            $expr = self::CURRENT_BUSINESS;
            $db->statement("
                CREATE TABLE bank_manual_deposits (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    amount numeric(12,2) NOT NULL,
                    deposit_date date NOT NULL,
                    reason varchar(255) NOT NULL,
                    recorded_by bigint NOT NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT bank_manual_deposits_amount_check CHECK (amount > 0),
                    CONSTRAINT bank_manual_deposits_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT bank_manual_deposits_recorded_by_foreign FOREIGN KEY (recorded_by, business_id) REFERENCES users(id, business_id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX bank_manual_deposits_business_date_index ON bank_manual_deposits (business_id, deposit_date)');
            $db->statement('CREATE INDEX bank_manual_deposits_recorded_by_index ON bank_manual_deposits (recorded_by)');

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement('ALTER TABLE bank_manual_deposits ENABLE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE bank_manual_deposits FORCE ROW LEVEL SECURITY');
            $db->statement("CREATE POLICY business_isolation ON bank_manual_deposits AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            // Admin only end to end, like bank_withdrawals: read and add, never change.
            $db->statement("CREATE POLICY bank_manual_deposits_select ON bank_manual_deposits FOR SELECT
                USING (current_setting('app.role', true) = 'admin')");
            $db->statement("CREATE POLICY bank_manual_deposits_insert ON bank_manual_deposits FOR INSERT
                WITH CHECK (current_setting('app.role', true) = 'admin')");
            $db->statement("GRANT SELECT, INSERT ON bank_manual_deposits TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE bank_manual_deposits_id_seq TO {$role}");
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement('ALTER TABLE bank_manual_deposits NO FORCE ROW LEVEL SECURITY');
            $n = $db->table('bank_manual_deposits')->count();
            if ($n > 0) {
                throw new RuntimeException("bank_manual_deposits migration (down) stopped before any change. {$n} rows exist.");
            }
            $db->statement('DROP TABLE bank_manual_deposits');
        });
    }
};
