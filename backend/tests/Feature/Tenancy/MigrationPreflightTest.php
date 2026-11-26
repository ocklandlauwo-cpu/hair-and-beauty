<?php

use App\Support\Tenancy\MultiTenantMigrationChecks as Checks;
use Illuminate\Support\Facades\DB;

/**
 * Runs $assert on the owner connection inside a transaction that is always rolled back.
 * The users unique indexes/checks are dropped first so pre-migration-shaped data
 * (formatted phones, case-variant emails) can be inserted.
 */
function withPreflightData(array $users, callable $assert): void
{
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        // DDL below needs an ACCESS EXCLUSIVE lock on users; fail fast instead of hanging.
        $owner->statement("SET LOCAL lock_timeout = '5s'");
        $owner->statement('ALTER TABLE users DROP CONSTRAINT users_phone_unique');
        $owner->statement('ALTER TABLE users DROP CONSTRAINT users_phone_digits_check');
        $owner->statement('ALTER TABLE users DROP CONSTRAINT users_email_unique');
        $owner->statement('DROP INDEX users_email_lower_unique');
        $owner->table('users')->whereNotNull('phone')->update(['phone' => null]);
        foreach ($users as [$email, $phone]) {
            $owner->table('users')->insert(['name' => $email, 'email' => $email, 'password' => 'x', 'role' => 'seller', 'is_active' => true, 'business_id' => 1, 'phone' => $phone]);
        }

        $assert($owner);
    } finally {
        $owner->rollBack();
    }
}

function preflightRan(): array
{
    return DB::connection('pgsql_owner')->table('migrations')->pluck('migration')->all();
}

test('duplicate phone check finds numbers that collide after normalization', function () {
    withPreflightData([
        ['a@pre.test', '0754 405 596'], ['b@pre.test', '+255754405596'], ['c@pre.test', '0711-000-111'],
        ['d@pre.test', '255711000111'], ['e@pre.test', '0700000001'], ['f@pre.test', '  '],
    ], function ($owner) {
        expect(Checks::duplicatePhones($owner))->toBe([
            '255711000111' => ['c@pre.test', 'd@pre.test'],
            '255754405596' => ['a@pre.test', 'b@pre.test'],
        ]);
    });
});

test('duplicate email check ignores case and surrounding spaces', function () {
    withPreflightData([
        ['Owner@Pre.test', null], ['owner@pre.test', null], [' OWNER@pre.test ', null], ['solo@pre.test', null],
    ], function ($owner) {
        expect(Checks::duplicateEmails($owner))->toBe([
            'owner@pre.test' => [' OWNER@pre.test ', 'Owner@Pre.test', 'owner@pre.test'],
        ]);
    });
});

test('preflight reports every pending problem at once, before any migration changes anything', function () {
    withPreflightData([
        ['a@pre.test', '0754 405 596'], ['b@pre.test', '+255754405596'], ['Dup@pre.test', null], ['dup@pre.test', null],
    ], function ($owner) {
        // Pretend no multi-tenant migration ran. The dev schema is already migrated, so the
        // schema checks fail too (composite FKs, swapped uniques): proof they are detected.
        $problems = Checks::preflightProblems($owner, []);
        $text = implode("\n", $problems);

        expect($text)
            ->toContain('Duplicate phone numbers: 255754405596: a@pre.test, b@pre.test.')
            ->toContain('Duplicate emails (ignoring case): dup@pre.test: Dup@pre.test, dup@pre.test.')
            ->toContain('Expected a unique constraint on categories(name); none found.')
            ->toContain('Expected a unique constraint on products(sku); none found.')
            ->toContain(Checks::TENANT_FKS_HEADER)
            ->toContain('sales_location_id_foreign: expected [FOREIGN KEY (location_id) REFERENCES locations(id) ON DELETE RESTRICT]')
            ->toContain(Checks::USER_FKS_HEADER)
            ->toContain('Foreign keys from users differ from what this migration expects: users_location_id_foreign');

        expect(fn () => Checks::assertPreflight($owner, []))
            ->toThrow(RuntimeException::class, 'Multi-tenant migration preflight failed. Nothing has been changed.');
    });
});

test('preflight passes the data checks on clean data', function () {
    withPreflightData([['x@pre.test', '0754 405 596'], ['y@pre.test', '0754 405 597']], function ($owner) {
        expect(Checks::duplicatePhones($owner))->toBe([])
            ->and(Checks::duplicateEmails($owner))->toBe([])
            ->and(Checks::roleCheckNames($owner))->toHaveCount(1);
    });
});

test('preflight is a no-op once the multi-tenant migrations have run', function () {
    $ran = preflightRan();
    foreach (Checks::MIGRATIONS as $migration) {
        expect($ran)->toContain($migration);
    }

    withPreflightData([['a@pre.test', '0754 405 596'], ['b@pre.test', '+255754405596'], ['Dup@pre.test', null], ['dup@pre.test', null]], function ($owner) use ($ran) {
        expect(Checks::preflightProblems($owner, $ran))->toBe([]);

        $migration = require database_path('migrations/2026_11_26_085900_preflight_multi_tenant_migrations.php');
        $migration->up(); // must not throw
    });
});

test('the migrations use the shared checks: 090200 reports duplicates with the shared message', function () {
    withPreflightData([['a@pre.test', '0754 405 596'], ['b@pre.test', '+255754405596']], function ($owner) {
        $migration = require database_path('migrations/2026_11_26_090200_add_tenancy_columns_to_users.php');

        expect(fn () => $migration->normalizePhones($owner))
            ->toThrow(RuntimeException::class, Checks::duplicatePhonesMessage(['255754405596' => ['a@pre.test', 'b@pre.test']]));
    });
});

test('the email migration stops with a readable list before changing anything', function () {
    withPreflightData([['Case@pre.test', null], ['case@pre.test', null], ['Upper@Pre.test', null]], function ($owner) {
        $migration = require database_path('migrations/2026_11_26_090240_normalize_user_emails.php');

        expect(fn () => $migration->canonicalizeEmails($owner))
            ->toThrow(RuntimeException::class, 'Duplicate emails (ignoring case): case@pre.test: Case@pre.test, case@pre.test.');
        expect($owner->table('users')->where('email', 'Upper@Pre.test')->exists())->toBeTrue();

        $owner->table('users')->where('email', 'Case@pre.test')->delete();
        expect($migration->canonicalizeEmails($owner))->toBe(1)
            ->and($owner->table('users')->where('email', 'upper@pre.test')->exists())->toBeTrue()
            ->and($migration->canonicalizeEmails($owner))->toBe(0);
    });
});

/**
 * The preflight runs before 090000 creates businesses. Simulate that by renaming the table
 * inside a rolled-back owner transaction (FKs follow the table by OID, nothing else changes),
 * then run every check: none may reference a relation that does not exist yet.
 */
test('preflight checks run when the businesses table does not exist yet', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        $owner->statement("SET LOCAL lock_timeout = '5s'");
        $owner->statement('ALTER TABLE businesses RENAME TO businesses_preflight_hidden');
        expect($owner->selectOne("SELECT to_regclass('public.businesses') AS r")->r)->toBeNull();

        $problems = Checks::preflightProblems($owner, []);
        // Only schema problems (dev schema is migrated); crucially no SQL error was raised.
        expect(implode("\n", $problems))->toContain('Foreign keys from users differ from what this migration expects');

        expect(Checks::userLocationForeignKeyProblem($owner))->toBeString();
    } finally {
        $owner->rollBack();
    }

    expect($owner->selectOne("SELECT to_regclass('public.businesses') AS r")->r)->toBe('businesses');
});
