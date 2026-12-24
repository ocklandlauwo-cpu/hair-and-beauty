<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One live debt reminder per order and key (auto:<order>:<date> or manual:<order>:<date>), enforced
 * by the database: two reminder requests at the same moment cannot both send and be charged. Same
 * pattern as sms_messages_summary_period_unique. Additive; stops before any change on duplicates.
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
            $db->statement('ALTER TABLE sms_messages NO FORCE ROW LEVEL SECURITY');
            $dupes = $db->selectOne("SELECT count(*) AS n FROM (SELECT 1 FROM sms_messages
                WHERE kind = 'debt_reminder' AND status IN ('pending', 'sent')
                GROUP BY business_id, customer_order_id, period_key HAVING count(*) > 1) d")->n;
            $db->statement('ALTER TABLE sms_messages FORCE ROW LEVEL SECURITY');
            if ($dupes > 0) {
                throw new RuntimeException("Debt reminder unique index (up) stopped before any change. {$dupes} duplicate reminders exist.");
            }
            $db->statement("CREATE UNIQUE INDEX sms_messages_debt_reminder_unique ON sms_messages (business_id, customer_order_id, period_key)
                WHERE kind = 'debt_reminder' AND status IN ('pending', 'sent')");
        });
    }

    public function down(): void
    {
        $this->db()->statement('DROP INDEX IF EXISTS sms_messages_debt_reminder_unique');
    }
};
