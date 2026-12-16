<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/* Hardening: history tables are append-only in the database (2026_12_16_100000). */

function aohEntry(array $over = []): int
{
    return DB::table('subscription_entries')->insertGetId(array_merge([
        'business_id' => 1, 'type' => 'extension', 'period_start' => '2031-01-01', 'period_end' => '2031-01-10',
        'amount' => 0, 'note' => 'Append-only test', 'created_at' => now(), 'updated_at' => now(),
    ], $over));
}

function aohLog(): int
{
    $admin = User::withoutGlobalScopes()->where('role', 'super_admin')->value('id')
        ?? User::factory()->create(['role' => 'super_admin', 'business_id' => null, 'location_id' => null])->id;
    $user = User::withoutGlobalScopes()->where('business_id', 1)->value('id');

    return DB::table('impersonation_logs')->insertGetId([
        'super_admin_id' => $admin, 'business_id' => 1, 'user_id' => $user, 'token_id' => null,
        'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function aohRefused(callable $fn, string $needle): void
{
    try {
        DB::transaction($fn);
        test()->fail('Expected the database to refuse the change.');
    } catch (QueryException $e) {
        expect($e->getMessage())->toContain($needle);
    }
}

it('never deletes a subscription entry and only lets it be voided once', function () {
    $id = aohEntry();

    aohRefused(fn () => DB::table('subscription_entries')->where('id', $id)->delete(), 'subscription_entries rows are never deleted');
    aohRefused(fn () => DB::table('subscription_entries')->where('id', $id)->update(['amount' => 5000]), 'can only be voided');

    DB::table('subscription_entries')->where('id', $id)->update(['voided_at' => now(), 'void_reason' => 'Mistake', 'updated_at' => now()]);
    expect(DB::table('subscription_entries')->where('id', $id)->value('void_reason'))->toBe('Mistake');

    aohRefused(fn () => DB::table('subscription_entries')->where('id', $id)->update(['void_reason' => 'Changed']), 'cannot change');
    aohRefused(fn () => DB::table('subscription_entries')->where('id', $id)->update(['voided_at' => null]), 'cannot change');
});

it('never deletes an impersonation log and only lets it be ended once', function () {
    $id = aohLog();

    aohRefused(fn () => DB::table('impersonation_logs')->where('id', $id)->delete(), 'impersonation_logs rows are never deleted');
    aohRefused(fn () => DB::table('impersonation_logs')->where('id', $id)->update(['ip' => '1.2.3.4']), 'can only be ended');

    DB::table('impersonation_logs')->where('id', $id)->update(['ended_at' => now(), 'updated_at' => now()]);
    aohRefused(fn () => DB::table('impersonation_logs')->where('id', $id)->update(['ended_at' => now()->addHour()]), 'cannot change');
});

it('never deletes rent payments, rent corrections or vehicle expenses', function () {
    foreach (['rent_payments', 'rental_corrections', 'vehicle_expenses'] as $table) {
        $trigger = DB::selectOne('SELECT 1 AS x FROM pg_trigger WHERE tgname = ?', ["{$table}_no_delete"]);
        expect($trigger)->not->toBeNull();
    }
});
