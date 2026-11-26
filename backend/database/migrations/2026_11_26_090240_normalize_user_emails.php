<?php

use App\Support\Tenancy\MultiTenantMigrationChecks;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Login matches lower(email), so emails must be unique ignoring case: otherwise an admin of
 * another business could create Owner@x.com and break owner@x.com's login. Emails become
 * canonical (trimmed, lowercase; the User model does the same on write) and a unique index on
 * lower(email) also stops raw inserts of case variants.
 *
 * users_email_unique is kept: it is redundant once every email is lowercase, but harmless,
 * and keeping it leaves down() a pure index drop.
 *
 * Runs on production data. If two users' emails differ only in case or spaces, the migration
 * stops with the list before changing anything; nothing is merged or deleted. The preflight
 * (2026_11_26_085900) runs the same check before any multi-tenant migration commits.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $this->canonicalizeEmails($db);
            $db->statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');
        });
    }

    /** Emails cannot be restored to their original case; they stay lowercase (valid for the old schema). */
    public function down(): void
    {
        DB::connection($this->connection)->statement('DROP INDEX IF EXISTS users_email_lower_unique');
    }

    /**
     * Stop if emails collide ignoring case, otherwise trim and lowercase them. Idempotent.
     * Returns the number of rows changed.
     */
    public function canonicalizeEmails(Connection $db): int
    {
        $duplicates = MultiTenantMigrationChecks::duplicateEmails($db);
        if ($duplicates !== []) {
            throw new RuntimeException(MultiTenantMigrationChecks::duplicateEmailsMessage($duplicates));
        }

        $changed = $db->update('UPDATE users SET email = lower(btrim(email)) WHERE email <> lower(btrim(email))');

        $message = "users email normalization: {$changed} row(s) changed";
        Log::info($message);
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            fwrite(STDOUT, "  {$message}\n");
        }

        return $changed;
    }
};
