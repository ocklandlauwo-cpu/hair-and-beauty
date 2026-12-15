<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle V3: rent payment approval (pending | approved | rejected), receipt numbers and payment SMS.
 *
 * - rent_payments gains status, approval / rejection columns, receipt_no and the arrears / credit
 *   snapshot taken at approval. Existing payments become approved; the column default is then 'pending' (approved_by = recorded_by) and get
 *   receipt numbers RC-000001… per business in id order; their snapshot stays null.
 * - rent_receipt_counters (one row per business) hands out receipt numbers without reuse.
 * - The unique reference index also ignores rejected payments, so a rejected entry frees its reference.
 * - sms_messages gains rent_payment_id and the kind 'rent_payment'.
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
            $this->assertUpPreflight($db);

            $expr = self::CURRENT_BUSINESS;

            $db->statement("
                ALTER TABLE rent_payments
                    ADD COLUMN status varchar(10) NOT NULL DEFAULT 'approved',
                    ADD COLUMN approved_by bigint NULL,
                    ADD COLUMN approved_at timestamp(0) without time zone NULL,
                    ADD COLUMN rejected_by bigint NULL,
                    ADD COLUMN rejected_at timestamp(0) without time zone NULL,
                    ADD COLUMN reject_reason text NULL,
                    ADD COLUMN receipt_no varchar(20) NULL,
                    ADD COLUMN arrears_after numeric(18,2) NULL,
                    ADD COLUMN credit_after numeric(18,2) NULL
            ");

            // The backfill must see every business's rows: the owner skips RLS only while it is not forced.
            $db->statement('ALTER TABLE rent_payments NO FORCE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE sms_messages NO FORCE ROW LEVEL SECURITY');

            $db->statement("
                UPDATE rent_payments p SET
                    approved_by = p.recorded_by,
                    approved_at = p.created_at,
                    receipt_no = 'RC-' || lpad(n.no::text, 6, '0')
                FROM (
                    SELECT id, row_number() OVER (PARTITION BY business_id ORDER BY id) AS no FROM rent_payments
                ) n
                WHERE n.id = p.id
            ");

            // New rows are pending unless the code approves them explicitly.
            $db->statement("ALTER TABLE rent_payments ALTER COLUMN status SET DEFAULT 'pending'");

            $db->statement("
                ALTER TABLE rent_payments
                    ADD CONSTRAINT rent_payments_status_check CHECK (status::text = ANY (ARRAY['pending'::text, 'approved'::text, 'rejected'::text])),
                    ADD CONSTRAINT rent_payments_approved_check CHECK ((status = 'approved') = (approved_at IS NOT NULL) AND (status = 'approved') = (receipt_no IS NOT NULL)),
                    ADD CONSTRAINT rent_payments_rejected_check CHECK ((status = 'rejected') = (rejected_at IS NOT NULL) AND (status = 'rejected') = (reject_reason IS NOT NULL)),
                    ADD CONSTRAINT rent_payments_rejected_not_voided_check CHECK (status <> 'rejected' OR voided_at IS NULL),
                    ADD CONSTRAINT rent_payments_approved_by_foreign FOREIGN KEY (approved_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (approved_by),
                    ADD CONSTRAINT rent_payments_rejected_by_foreign FOREIGN KEY (rejected_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (rejected_by)
            ");
            $db->statement('CREATE INDEX rent_payments_approved_by_index ON rent_payments (approved_by)');
            $db->statement('CREATE INDEX rent_payments_rejected_by_index ON rent_payments (rejected_by)');
            $db->statement('CREATE INDEX rent_payments_business_status_index ON rent_payments (business_id, status)');
            $db->statement('CREATE UNIQUE INDEX rent_payments_receipt_no_unique ON rent_payments (business_id, receipt_no) WHERE receipt_no IS NOT NULL');

            $db->statement('DROP INDEX rent_payments_reference_unique');
            $db->statement("CREATE UNIQUE INDEX rent_payments_reference_unique ON rent_payments (business_id, lower(reference))
                WHERE reference IS NOT NULL AND voided_at IS NULL AND status <> 'rejected'");

            $db->statement("
                CREATE TABLE rent_receipt_counters (
                    business_id bigint PRIMARY KEY DEFAULT {$expr},
                    last_no bigint NOT NULL DEFAULT 0,
                    CONSTRAINT rent_receipt_counters_last_no_check CHECK (last_no >= 0),
                    CONSTRAINT rent_receipt_counters_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id)
                )
            ");
            $db->statement('
                INSERT INTO rent_receipt_counters (business_id, last_no)
                SELECT business_id, count(*) FROM rent_payments GROUP BY business_id
            ');

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement('ALTER TABLE rent_receipt_counters ENABLE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE rent_receipt_counters FORCE ROW LEVEL SECURITY');
            $db->statement("CREATE POLICY business_isolation ON rent_receipt_counters AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
            $db->statement("CREATE POLICY rent_receipt_counters_admin ON rent_receipt_counters FOR ALL
                USING (current_setting('app.role', true) = 'admin')
                WITH CHECK (current_setting('app.role', true) = 'admin')");
            $db->statement("GRANT SELECT, INSERT, UPDATE ON rent_receipt_counters TO {$role}");

            $db->statement('ALTER TABLE sms_messages ADD COLUMN rent_payment_id bigint NULL');
            $db->statement('ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_rent_payment_id_foreign
                FOREIGN KEY (rent_payment_id, business_id) REFERENCES rent_payments(id, business_id) ON DELETE SET NULL (rent_payment_id)');
            $db->statement('CREATE INDEX sms_messages_rent_payment_id_index ON sms_messages (rent_payment_id)');
            $db->statement('ALTER TABLE sms_messages DROP CONSTRAINT sms_messages_kind_check');
            $db->statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_kind_check
                CHECK (kind::text = ANY (ARRAY['summary'::text, 'customer'::text, 'rent_payment'::text]))");

            $db->statement('ALTER TABLE rent_payments FORCE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE sms_messages FORCE ROW LEVEL SECURITY');
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement('ALTER TABLE rent_payments NO FORCE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE sms_messages NO FORCE ROW LEVEL SECURITY');

            $problems = [];
            $pending = $db->table('rent_payments')->where('status', '<>', 'approved')->count();
            if ($pending > 0) {
                $problems[] = "{$pending} rent payment(s) are pending or rejected.";
            }
            $sms = $db->table('sms_messages')->where('kind', 'rent_payment')->count();
            if ($sms > 0) {
                $problems[] = "{$sms} payment SMS row(s) exist.";
            }
            if ($problems !== []) {
                throw new RuntimeException('Rent payment approval migration (down) stopped before any change. '.implode(' ', $problems));
            }

            $db->statement('ALTER TABLE sms_messages DROP CONSTRAINT sms_messages_kind_check');
            $db->statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_kind_check
                CHECK (kind::text = ANY (ARRAY['summary'::text, 'customer'::text]))");
            $db->statement('ALTER TABLE sms_messages DROP COLUMN rent_payment_id');

            $db->statement('DROP TABLE rent_receipt_counters');

            $db->statement('DROP INDEX rent_payments_reference_unique');
            $db->statement('CREATE UNIQUE INDEX rent_payments_reference_unique ON rent_payments (business_id, lower(reference)) WHERE reference IS NOT NULL AND voided_at IS NULL');
            $db->statement('DROP INDEX rent_payments_receipt_no_unique');
            $db->statement('ALTER TABLE rent_payments
                DROP COLUMN status, DROP COLUMN approved_by, DROP COLUMN approved_at, DROP COLUMN rejected_by,
                DROP COLUMN rejected_at, DROP COLUMN reject_reason, DROP COLUMN receipt_no,
                DROP COLUMN arrears_after, DROP COLUMN credit_after');

            $db->statement('ALTER TABLE rent_payments FORCE ROW LEVEL SECURITY');
            $db->statement('ALTER TABLE sms_messages FORCE ROW LEVEL SECURITY');
        });
    }

    private function assertUpPreflight(Connection $db): void
    {
        $problems = [];

        if ($db->selectOne('SELECT to_regclass(?) AS r', ['public.rent_receipt_counters'])->r !== null) {
            $problems[] = 'rent_receipt_counters already exists.';
        }
        foreach (['rent_payments', 'sms_messages'] as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r === null) {
                $problems[] = "{$table} is missing.";
            }
        }
        if ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'rent_payments' AND column_name = 'status'")) {
            $problems[] = 'rent_payments.status already exists.';
        }

        if ($problems !== []) {
            throw new RuntimeException('Rent payment approval migration (up) stopped before any change. '.implode(' ', $problems));
        }
    }
};
