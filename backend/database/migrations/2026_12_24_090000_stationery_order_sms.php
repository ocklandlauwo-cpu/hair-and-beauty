<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery Phase 3, stage P3-1: order ready and debt reminder SMS.
 *
 * - sms_messages: kinds order_ready and debt_reminder, and customer_order_id (the order's SMS history;
 *   debt reminders are counted from it).
 * - customer_orders: ready_sms_at / ready_sms_error (the ready SMS was sent, or why it was not).
 *
 * Additive. One transaction with a 10-second lock_timeout.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const KINDS_BEFORE = ['summary', 'customer', 'rent_payment'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private function kinds(Connection $db, array $kinds): void
    {
        $list = implode(', ', array_map(fn ($k) => "'{$k}'::text", $kinds));
        $db->statement('ALTER TABLE sms_messages DROP CONSTRAINT sms_messages_kind_check');
        $db->statement("ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_kind_check CHECK (kind::text = ANY (ARRAY[{$list}]))");
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            if ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_name = 'sms_messages' AND column_name = 'customer_order_id'") !== null) {
                throw new RuntimeException('Order SMS migration (up) stopped before any change. sms_messages.customer_order_id already exists.');
            }
            $this->kinds($db, [...self::KINDS_BEFORE, 'order_ready', 'debt_reminder']);
            $db->statement('ALTER TABLE sms_messages ADD COLUMN customer_order_id bigint NULL');
            $db->statement('ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_customer_order_id_foreign
                FOREIGN KEY (customer_order_id, business_id) REFERENCES customer_orders(id, business_id) ON DELETE RESTRICT');
            $db->statement('CREATE INDEX sms_messages_customer_order_id_index ON sms_messages (customer_order_id)');
            $db->statement('ALTER TABLE customer_orders ADD COLUMN ready_sms_at timestamp(0) without time zone NULL');
            $db->statement('ALTER TABLE customer_orders ADD COLUMN ready_sms_error varchar(255) NULL');
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $db->statement('ALTER TABLE sms_messages NO FORCE ROW LEVEL SECURITY');
            $n = $db->table('sms_messages')->whereIn('kind', ['order_ready', 'debt_reminder'])->count();
            $db->statement('ALTER TABLE sms_messages FORCE ROW LEVEL SECURITY');
            if ($n > 0) {
                throw new RuntimeException("Order SMS migration (down) stopped before any change. {$n} order SMS exist.");
            }
            $db->statement('ALTER TABLE customer_orders DROP COLUMN ready_sms_error');
            $db->statement('ALTER TABLE customer_orders DROP COLUMN ready_sms_at');
            $db->statement('ALTER TABLE sms_messages DROP CONSTRAINT sms_messages_customer_order_id_foreign');
            $db->statement('DROP INDEX sms_messages_customer_order_id_index');
            $db->statement('ALTER TABLE sms_messages DROP COLUMN customer_order_id');
            $this->kinds($db, self::KINDS_BEFORE);
        });
    }
};
