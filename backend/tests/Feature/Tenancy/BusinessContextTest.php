<?php

use App\Models\Business;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

function gucValue(string $name): ?string
{
    return DB::selectOne('select current_setting(?, true) as v', [$name])->v;
}

test('business 1 exists as Hair & Beauty', function () {
    expect(Business::find(1)->slug)->toBe('hair-beauty');
});

test('set() writes the session variable', function () {
    BusinessContext::set(1);

    expect(gucValue('app.business_id'))->toBe('1')
        ->and(BusinessContext::id())->toBe(1);
});

test('run() restores previous context', function () {
    BusinessContext::set(1);
    $prevRole = gucValue('app.role');
    $prevLocs = gucValue('app.location_ids');
    $other = Business::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'industry' => 'retail']);

    $result = BusinessContext::run($other, function () use ($other) {
        expect(BusinessContext::id())->toBe($other->id)
            ->and(gucValue('app.business_id'))->toBe((string) $other->id)
            ->and(gucValue('app.role'))->toBe('admin')
            ->and(gucValue('app.location_ids'))->toBe('[]');

        return 'ok';
    }, 'admin');

    expect($result)->toBe('ok')
        ->and(BusinessContext::id())->toBe(1)
        ->and(gucValue('app.role'))->toBe($prevRole)
        ->and(gucValue('app.location_ids'))->toBe($prevLocs);

    expect(fn () => BusinessContext::run($other->id, fn () => throw new RuntimeException('boom')))
        ->toThrow(RuntimeException::class);

    expect(BusinessContext::id())->toBe(1)
        ->and(gucValue('app.business_id'))->toBe('1')
        ->and(gucValue('app.role'))->toBe($prevRole);
});
