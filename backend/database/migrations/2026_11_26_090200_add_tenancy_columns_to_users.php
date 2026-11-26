<?php

use App\Support\PhoneNumber;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * users get:
 *  - business_id: FK to businesses, NULL only for the platform super_admin
 *    (CHECK users_business_role_check). Defaults to the session's app.business_id,
 *    like the tenant tables, so raw inserts inside a business context get the right business.
 *  - role super_admin (the enum CHECK is re-created with 4 values).
 *  - phone: normalized (PhoneNumber::normalize) and UNIQUE, so every format of one
 *    number maps to one user at login.
 *
 * users stays outside RLS: login must find a user before any business context exists.
 *
 * Runs on production data. If normalized phones collide, the migration stops with the
 * list of phones and emails and the whole transaction (including normalization) rolls back;
 * nothing is merged or deleted. Fix the data by hand and re-run.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const ROLES_BEFORE = ['admin', 'store_keeper', 'seller'];

    private const ROLES_AFTER = ['super_admin', 'admin', 'store_keeper', 'seller'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $roleCheck = $this->roleCheckName($db);

            $db->statement('ALTER TABLE users ADD COLUMN business_id bigint NULL REFERENCES businesses(id) ON DELETE RESTRICT');
            // No super_admin exists yet (the role CHECK does not allow it), so every user is business 1.
            $db->statement('UPDATE users SET business_id = 1');

            $this->normalizePhones($db);

            $db->statement("ALTER TABLE users ALTER COLUMN business_id SET DEFAULT NULLIF(current_setting('app.business_id', true), '')::bigint");
            $db->statement('CREATE INDEX users_business_id_index ON users (business_id)');
            $db->statement('ALTER TABLE users ADD CONSTRAINT users_phone_unique UNIQUE (phone)');
            $db->statement("ALTER TABLE users DROP CONSTRAINT {$roleCheck}");
            $db->statement('ALTER TABLE users ADD CONSTRAINT users_role_check CHECK ('.$this->roleIn(self::ROLES_AFTER).')');
            $db->statement("ALTER TABLE users ADD CONSTRAINT users_business_role_check CHECK ((role = 'super_admin') = (business_id IS NULL))");
        });
    }

    /**
     * Note: down() cannot un-normalize phones; they stay in canonical form (a valid
     * value for the old schema). It refuses to run while super_admin users exist,
     * because the old role CHECK cannot hold them.
     */
    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $superAdmins = $db->table('users')->where('role', 'super_admin')->pluck('email')->all();
            if ($superAdmins !== []) {
                throw new RuntimeException('Cannot roll back while super_admin users exist: '.implode(', ', $superAdmins));
            }

            $db->statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_business_role_check');
            $db->statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check');
            $db->statement('ALTER TABLE users ADD CONSTRAINT users_role_check CHECK ('.$this->roleIn(self::ROLES_BEFORE).')');
            $db->statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_phone_unique');
            $db->statement('ALTER TABLE users DROP COLUMN IF EXISTS business_id');
        });
    }

    /**
     * Rewrite every phone to its canonical form (blank becomes NULL), then stop if two users
     * share a canonical phone. Idempotent: canonical phones are left untouched.
     * Returns the number of rows changed.
     */
    public function normalizePhones(Connection $db): int
    {
        $changed = 0;

        foreach ($db->table('users')->whereNotNull('phone')->orderBy('id')->get(['id', 'phone']) as $user) {
            $normalized = PhoneNumber::normalize($user->phone);
            $normalized = $normalized === '' ? null : $normalized;

            if ($normalized !== $user->phone) {
                $db->table('users')->where('id', $user->id)->update(['phone' => $normalized]);
                $changed++;
            }
        }

        $message = "users phone normalization: {$changed} row(s) changed";
        Log::info($message);
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            fwrite(STDOUT, "  {$message}\n");
        }

        $duplicates = $db->select("
            SELECT phone, string_agg(email, ', ' ORDER BY email) AS emails
            FROM users
            WHERE phone IS NOT NULL
            GROUP BY phone
            HAVING count(*) > 1
            ORDER BY phone
        ");

        if ($duplicates !== []) {
            $list = collect($duplicates)->map(fn ($d) => "{$d->phone}: {$d->emails}")->implode('; ');
            throw new RuntimeException("Duplicate phone numbers: {$list}. Give each user a distinct phone (or clear it) and re-run the migration.");
        }

        return $changed;
    }

    /**
     * Laravel's enum() is a CHECK constraint on PostgreSQL. Find it by its definition
     * instead of trusting the conventional name.
     */
    private function roleCheckName(Connection $db): string
    {
        $checks = collect($db->select("
            SELECT conname, pg_get_constraintdef(oid) AS def
            FROM pg_constraint
            WHERE conrelid = 'public.users'::regclass AND contype = 'c'
        "))->filter(fn ($c) => str_contains($c->def, '(role)') && str_contains($c->def, 'store_keeper'));

        if ($checks->count() !== 1) {
            throw new RuntimeException('Expected exactly one role CHECK constraint on users, found: '.$checks->pluck('conname')->implode(', '));
        }

        return $checks->first()->conname;
    }

    private function roleIn(array $roles): string
    {
        return "role IN ('".implode("', '", $roles)."')";
    }
};
