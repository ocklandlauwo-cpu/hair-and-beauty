<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

test('factory user belongs to business 1', function () {
    $user = User::factory()->create();

    expect($user->business_id)->toBe(1)
        ->and($user->fresh()->business_id)->toBe(1)
        ->and($user->business->id)->toBe(1)
        ->and($user->isSuperAdmin())->toBeFalse();
});

test('super admin has no business', function () {
    $user = User::factory()->superAdmin()->create();

    expect($user->fresh()->business_id)->toBeNull()
        ->and($user->role)->toBe('super_admin')
        ->and($user->isSuperAdmin())->toBeTrue();
});

test('a non super admin must have a business', function () {
    expect(fn () => DB::transaction(fn () => User::withoutEvents(fn () => User::factory()->create(['role' => 'seller', 'business_id' => null]))))
        ->toThrow(QueryException::class, 'users_business_role_check');
});

test('a super admin cannot have a business', function () {
    expect(fn () => DB::transaction(fn () => User::factory()->create(['role' => 'super_admin', 'business_id' => 1])))
        ->toThrow(QueryException::class, 'users_business_role_check');
});

test('raw inserts without business_id take the business from context', function () {
    $id = DB::table('users')->insertGetId(['name' => 'Raw', 'email' => uniqid().'@t.com', 'password' => 'x', 'role' => 'seller', 'is_active' => true]);

    expect((int) DB::table('users')->where('id', $id)->value('business_id'))->toBe(1);
});

test('phone is stored normalized', function () {
    $user = User::factory()->create(['phone' => '0754 405 596']);

    expect($user->fresh()->phone)->toBe('255754405596');
});

test('blank phone is stored as null', function () {
    $a = User::factory()->create(['phone' => '']);
    $b = User::factory()->create(['phone' => '  ']);

    expect($a->fresh()->phone)->toBeNull()->and($b->fresh()->phone)->toBeNull();
});

test('the same phone in another format is rejected', function () {
    User::factory()->create(['phone' => '0754405596']);

    expect(fn () => DB::transaction(fn () => User::factory()->create(['phone' => '+255754405596'])))
        ->toThrow(QueryException::class, 'users_phone_unique');
});

test('a sale cannot be attributed to another business user', function () {
    $b = Business::create(['name' => 'Other Biz', 'slug' => 'other-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail']);
    $foreignUser = BusinessContext::run($b, fn () => User::factory()->create(['business_id' => $b->id]));
    $locId = DB::table('locations')->insertGetId(['name' => 'ULoc'.uniqid(), 'type' => 'store', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => DB::transaction(fn () => DB::table('sales')->insert([
        'location_id' => $locId, 'sold_by' => $foreignUser->id, 'payment_method' => 'nmb',
        'total_amount' => 100, 'discount_amount' => 0, 'sale_date' => today(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'foreign key constraint "sales_sold_by_foreign"');

    // A same-business user still works.
    $ownUser = User::factory()->create();
    DB::table('sales')->insert([
        'location_id' => $locId, 'sold_by' => $ownUser->id, 'payment_method' => 'nmb',
        'total_amount' => 100, 'discount_amount' => 0, 'sale_date' => today(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(DB::table('sales')->where('location_id', $locId)->count())->toBe(1);
});

/**
 * Replays the migration's phone step against pre-migration-shaped data: on the owner
 * connection, in a transaction that is always rolled back, the unique index is dropped
 * and raw (un-normalized) phones are inserted.
 */
function withPreMigrationPhones(array $phones, callable $assert): void
{
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();

    try {
        // The DDL below needs an ACCESS EXCLUSIVE lock on users. The owner connection is not
        // part of the test's DatabaseTransactions transaction, so if the default connection
        // held any lock on users (e.g. a query earlier in this test) this would wait forever.
        // Fail fast instead of hanging the suite.
        $owner->statement("SET LOCAL lock_timeout = '5s'");
        $owner->statement('ALTER TABLE users DROP CONSTRAINT users_phone_unique');
        $owner->statement('ALTER TABLE users DROP CONSTRAINT users_phone_digits_check');
        $owner->table('users')->whereNotNull('phone')->update(['phone' => null]);
        foreach ($phones as $email => $phone) {
            $owner->table('users')->insert(['name' => $email, 'email' => $email, 'password' => 'x', 'role' => 'seller', 'is_active' => true, 'business_id' => 1, 'phone' => $phone]);
        }

        $migration = require database_path('migrations/2026_11_26_090200_add_tenancy_columns_to_users.php');
        $assert($migration, $owner);
    } finally {
        $owner->rollBack();
    }
}

test('migration normalizes existing phones idempotently', function () {
    withPreMigrationPhones(['a@dup.test' => '0754 405 596', 'b@dup.test' => '255700000001', 'c@dup.test' => '  '], function ($migration, $owner) {
        expect($migration->normalizePhones($owner))->toBe(2)
            ->and($owner->table('users')->where('email', 'a@dup.test')->value('phone'))->toBe('255754405596')
            ->and($owner->table('users')->where('email', 'b@dup.test')->value('phone'))->toBe('255700000001')
            ->and($owner->table('users')->where('email', 'c@dup.test')->value('phone'))->toBeNull()
            ->and($migration->normalizePhones($owner))->toBe(0);
    });
});

test('migration stops with a readable list when normalized phones collide', function () {
    withPreMigrationPhones([
        'a@dup.test' => '0754 405 596', 'b@dup.test' => '+255754405596', 'c@dup.test' => '0711-000-111', 'd@dup.test' => '255711000111',
    ], function ($migration, $owner) {
        expect(fn () => $migration->normalizePhones($owner))->toThrow(
            RuntimeException::class,
            'Duplicate phone numbers: 255711000111: c@dup.test, d@dup.test; 255754405596: a@dup.test, b@dup.test.'
        );

        // Nothing was merged or deleted.
        expect($owner->table('users')->where('email', 'like', '%@dup.test')->count())->toBe(4);
    });
});

test('a raw insert cannot store a formatted phone', function () {
    expect(fn () => DB::transaction(fn () => DB::table('users')->insert([
        'name' => 'Raw Phone', 'email' => uniqid().'@t.com', 'password' => 'x', 'role' => 'seller', 'is_active' => true, 'phone' => '0754 405 596',
    ])))->toThrow(QueryException::class, 'users_phone_digits_check');
});

test('a user cannot be assigned to another business location', function () {
    $b = Business::create(['name' => 'Other Biz', 'slug' => 'other-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail']);
    $foreignLoc = BusinessContext::run($b, fn () => DB::table('locations')->insertGetId([
        'name' => 'BLoc'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $ownLoc = DB::table('locations')->insertGetId([
        'name' => 'OLoc'.uniqid(), 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => DB::transaction(fn () => User::factory()->create(['location_id' => $foreignLoc])))
        ->toThrow(QueryException::class, 'foreign key constraint "users_location_id_foreign"');

    expect(User::factory()->create(['location_id' => $ownLoc])->fresh()->location_id)->toBe($ownLoc);
});
