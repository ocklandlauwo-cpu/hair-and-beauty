<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Hardening: history tables are append-only in the database, not only in application code
 * (db:bootstrap grants the app role DELETE on every table).
 *
 * - subscription_entries: never deleted; an update may only void an entry once (voided_at, voided_by,
 *   void_reason, with updated_at) or clear a user reference (ON DELETE SET NULL of created_by / voided_by).
 * - impersonation_logs: never deleted; an update may only set ended_at once (with updated_at) or clear
 *   a user reference.
 * - rent_payments, rental_corrections, vehicle_expenses: never deleted (payments and expenses are voided,
 *   corrections are the audit trail). Their other updates follow the application rules as before.
 *
 * Dropping a table (a migration's down()) does not fire these triggers.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const NO_DELETE = ['rent_payments', 'rental_corrections', 'vehicle_expenses', 'subscription_entries', 'impersonation_logs'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");

            $db->statement("
                CREATE OR REPLACE FUNCTION history_no_delete() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    RAISE EXCEPTION '% rows are never deleted', TG_TABLE_NAME USING ERRCODE = 'restrict_violation';
                END
                \$\$
            ");

            // Everything except the listed columns must stay the same.
            $db->statement("
                CREATE OR REPLACE FUNCTION subscription_entries_update_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
                DECLARE
                    free text[] := ARRAY['voided_at', 'voided_by', 'void_reason', 'updated_at', 'created_by'];
                BEGIN
                    IF (to_jsonb(NEW) - free) IS DISTINCT FROM (to_jsonb(OLD) - free) THEN
                        RAISE EXCEPTION 'subscription_entries rows can only be voided' USING ERRCODE = 'restrict_violation';
                    END IF;
                    -- A user reference may only be cleared (ON DELETE SET NULL), never changed.
                    IF NEW.created_by IS DISTINCT FROM OLD.created_by AND NEW.created_by IS NOT NULL THEN
                        RAISE EXCEPTION 'subscription_entries.created_by cannot change' USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF OLD.voided_at IS NOT NULL AND (
                        NEW.voided_at IS DISTINCT FROM OLD.voided_at OR NEW.void_reason IS DISTINCT FROM OLD.void_reason
                        OR (NEW.voided_by IS DISTINCT FROM OLD.voided_by AND NEW.voided_by IS NOT NULL)
                    ) THEN
                        RAISE EXCEPTION 'a voided subscription entry cannot change' USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END
                \$\$
            ");

            $db->statement("
                CREATE OR REPLACE FUNCTION impersonation_logs_update_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
                DECLARE
                    free text[] := ARRAY['ended_at', 'updated_at', 'super_admin_id', 'user_id'];
                BEGIN
                    IF (to_jsonb(NEW) - free) IS DISTINCT FROM (to_jsonb(OLD) - free) THEN
                        RAISE EXCEPTION 'impersonation_logs rows can only be ended' USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF (NEW.super_admin_id IS DISTINCT FROM OLD.super_admin_id AND NEW.super_admin_id IS NOT NULL)
                        OR (NEW.user_id IS DISTINCT FROM OLD.user_id AND NEW.user_id IS NOT NULL) THEN
                        RAISE EXCEPTION 'impersonation_logs user references cannot change' USING ERRCODE = 'restrict_violation';
                    END IF;
                    IF OLD.ended_at IS NOT NULL AND NEW.ended_at IS DISTINCT FROM OLD.ended_at THEN
                        RAISE EXCEPTION 'an ended impersonation log cannot change' USING ERRCODE = 'restrict_violation';
                    END IF;
                    RETURN NEW;
                END
                \$\$
            ");

            foreach (self::NO_DELETE as $table) {
                $db->statement("CREATE TRIGGER {$table}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION history_no_delete()");
            }
            $db->statement('CREATE TRIGGER subscription_entries_update_guard BEFORE UPDATE ON subscription_entries FOR EACH ROW EXECUTE FUNCTION subscription_entries_update_guard()');
            $db->statement('CREATE TRIGGER impersonation_logs_update_guard BEFORE UPDATE ON impersonation_logs FOR EACH ROW EXECUTE FUNCTION impersonation_logs_update_guard()');
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            foreach (self::NO_DELETE as $table) {
                $db->statement("DROP TRIGGER IF EXISTS {$table}_no_delete ON {$table}");
            }
            $db->statement('DROP TRIGGER IF EXISTS subscription_entries_update_guard ON subscription_entries');
            $db->statement('DROP TRIGGER IF EXISTS impersonation_logs_update_guard ON impersonation_logs');
            $db->statement('DROP FUNCTION IF EXISTS subscription_entries_update_guard()');
            $db->statement('DROP FUNCTION IF EXISTS impersonation_logs_update_guard()');
            $db->statement('DROP FUNCTION IF EXISTS history_no_delete()');
        });
    }
};
