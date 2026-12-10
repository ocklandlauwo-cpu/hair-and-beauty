<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SMS through Beem Africa: sms_messages (one row per recipient message, summary or customer)
 * and sms_charges (which allowance / add-on entry paid for it). Both are tenant tables.
 *
 * Composite FKs to users / clients / sms_messages carry business_id. subscription_entries is a
 * platform table with no (id, business_id) unique key, so sms_charges.subscription_entry_id is a
 * plain FK (entries are never deleted, only voided).
 *
 * Deleting a client or user never deletes SMS history (SET NULL on the column only);
 * a message's charges are deleted with it.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const CURRENT_BUSINESS = "NULLIF(current_setting('app.business_id', true), '')::bigint";

    private const KINDS = ['summary', 'customer'];

    private const STATUSES = ['pending', 'sent', 'failed', 'skipped'];

    private const SOURCES = ['allowance', 'addon'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            // Fail the deploy cleanly if a long query holds a table, rather than queueing requests behind the lock.
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->assertUpPreflight($db);

            $expr = self::CURRENT_BUSINESS;
            $kinds = $this->quotedList(self::KINDS);
            $statuses = $this->quotedList(self::STATUSES);
            $sources = $this->quotedList(self::SOURCES);

            $db->statement("
                CREATE TABLE sms_messages (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    kind varchar(20) NOT NULL,
                    phone varchar(20) NULL,
                    user_id bigint NULL,
                    client_id bigint NULL,
                    message text NOT NULL,
                    segments integer NOT NULL DEFAULT 0,
                    status varchar(20) NOT NULL DEFAULT 'pending',
                    attempts integer NOT NULL DEFAULT 0,
                    provider_ref varchar(100) NULL,
                    error text NULL,
                    sent_by bigint NULL,
                    period_key varchar(40) NULL,
                    created_at timestamp(0) without time zone NULL,
                    updated_at timestamp(0) without time zone NULL,
                    CONSTRAINT sms_messages_id_business_id_unique UNIQUE (id, business_id),
                    CONSTRAINT sms_messages_kind_check CHECK (kind::text = ANY (ARRAY[{$kinds}])),
                    CONSTRAINT sms_messages_status_check CHECK (status::text = ANY (ARRAY[{$statuses}])),
                    CONSTRAINT sms_messages_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT sms_messages_user_id_foreign FOREIGN KEY (user_id, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (user_id),
                    CONSTRAINT sms_messages_client_id_foreign FOREIGN KEY (client_id, business_id) REFERENCES clients(id, business_id) ON DELETE SET NULL (client_id),
                    CONSTRAINT sms_messages_sent_by_foreign FOREIGN KEY (sent_by, business_id) REFERENCES users(id, business_id) ON DELETE SET NULL (sent_by)
                )
            ");
            $db->statement('CREATE INDEX sms_messages_business_id_index ON sms_messages (business_id)');
            $db->statement('CREATE INDEX sms_messages_user_id_index ON sms_messages (user_id)');
            $db->statement('CREATE INDEX sms_messages_client_id_index ON sms_messages (client_id)');
            $db->statement('CREATE INDEX sms_messages_sent_by_index ON sms_messages (sent_by)');
            $db->statement('CREATE INDEX sms_messages_business_created_index ON sms_messages (business_id, created_at)');
            // One live summary per period and phone: a scheduler running twice cannot double-send.
            $db->statement("CREATE UNIQUE INDEX sms_messages_summary_period_unique ON sms_messages (business_id, period_key, phone)
                WHERE kind = 'summary' AND status IN ('pending', 'sent')");

            $db->statement("
                CREATE TABLE sms_charges (
                    id bigserial PRIMARY KEY,
                    business_id bigint NOT NULL DEFAULT {$expr},
                    sms_message_id bigint NOT NULL,
                    source varchar(20) NOT NULL,
                    subscription_entry_id bigint NULL,
                    segments integer NOT NULL,
                    created_at timestamp(0) without time zone NULL,
                    CONSTRAINT sms_charges_source_check CHECK (source::text = ANY (ARRAY[{$sources}])),
                    CONSTRAINT sms_charges_segments_check CHECK (segments > 0),
                    CONSTRAINT sms_charges_business_id_foreign FOREIGN KEY (business_id) REFERENCES businesses(id),
                    CONSTRAINT sms_charges_sms_message_id_foreign FOREIGN KEY (sms_message_id, business_id) REFERENCES sms_messages(id, business_id) ON DELETE CASCADE,
                    CONSTRAINT sms_charges_subscription_entry_id_foreign FOREIGN KEY (subscription_entry_id) REFERENCES subscription_entries(id) ON DELETE RESTRICT
                )
            ");
            $db->statement('CREATE INDEX sms_charges_business_id_index ON sms_charges (business_id)');
            $db->statement('CREATE INDEX sms_charges_sms_message_id_index ON sms_charges (sms_message_id)');
            $db->statement('CREATE INDEX sms_charges_subscription_entry_id_index ON sms_charges (subscription_entry_id)');
            $db->statement('CREATE INDEX sms_charges_business_created_index ON sms_charges (business_id, created_at)');

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            foreach (['sms_messages', 'sms_charges'] as $table) {
                $db->statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
                $db->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
                $db->statement("CREATE POLICY business_isolation ON {$table} AS RESTRICTIVE FOR ALL USING (business_id = {$expr}) WITH CHECK (business_id = {$expr})");
                // Sending is an admin action (permission sms.send is admin-based); jobs run as admin via BusinessContext.
                $db->statement("CREATE POLICY {$table}_admin ON {$table} FOR ALL
                    USING (current_setting('app.role', true) = 'admin')
                    WITH CHECK (current_setting('app.role', true) = 'admin')");
                $db->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO {$role}");
                $db->statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO {$role}");
            }
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $messages = $db->table('sms_messages')->count();
            if ($messages > 0) {
                throw new RuntimeException("SMS tables migration (down) stopped before any change. {$messages} SMS message(s) exist.");
            }

            $db->statement('DROP TABLE sms_charges');
            $db->statement('DROP TABLE sms_messages');
        });
    }

    private function assertUpPreflight(Connection $db): void
    {
        $problems = [];

        foreach (['sms_messages', 'sms_charges'] as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r !== null) {
                $problems[] = "{$table} already exists.";
            }
        }

        foreach (['users_id_business_id_unique' => 'users', 'clients_id_business_id_unique' => 'clients'] as $name => $table) {
            if (! $db->selectOne('SELECT 1 AS x FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass', [$name, "public.{$table}"])) {
                $problems[] = "Expected unique constraint {$name} on {$table}; none found.";
            }
        }

        if ($db->selectOne("SELECT to_regclass('public.subscription_entries') AS r")->r === null) {
            $problems[] = 'subscription_entries is missing.';
        }

        if ($problems !== []) {
            throw new RuntimeException('SMS tables migration (up) stopped before any change. '.implode(' ', $problems));
        }
    }

    private function quotedList(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }
};
