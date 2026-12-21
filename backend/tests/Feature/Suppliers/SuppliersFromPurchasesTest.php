<?php

use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

/* suppliers:from-purchases: typed supplier names on past purchases become suppliers, with merges. */

require_once __DIR__.'/../Stationery/stationery_helpers.php';

it('creates suppliers from typed names, merges aliases, links purchases, and is safe to run again', function () {
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $product = svStocked($admin, $shop, 'Shampoo', 1, 100);
    foreach (['Wawa cosmetics', 'WAWA  COSMETICS', 'HAWA HAIR COLLECTION', 'Cosmetics point', 'My supplier',
        'Kwayu cosmetics', 'Daniel kwayu cosmetics', 'Daniel Kwayu Cosmetics'] as $typed) {
        $this->postJson('/api/v1/purchases', ['purchase_date' => today()->toDateString(), 'location_id' => $shop,
            'supplier_name' => $typed, 'items' => [['product_id' => $product, 'quantity' => 1, 'unit_cost' => 90]]])->assertCreated();
    }
    $slug = DB::table('businesses')->where('id', $b->id)->value('slug');
    $suppliers = fn () => BusinessContext::run($b, fn () => DB::table('suppliers')->orderBy('name')->pluck('name')->all());

    // Dry run: shows the plan, writes nothing.
    $this->artisan('suppliers:from-purchases', ['--business' => $slug, '--merge' => ['Daniel kwayu cosmetics=Kwayu cosmetics']])
        ->expectsOutputToContain('DRY RUN')->assertSuccessful();
    expect($suppliers())->toBe([]);

    $this->artisan('suppliers:from-purchases', ['--business' => $slug, '--merge' => ['Daniel kwayu cosmetics=Kwayu cosmetics'], '--commit' => true])
        ->expectsOutputToContain('5 suppliers, 8 purchases linked')->assertSuccessful();
    expect($suppliers())->toBe(['Cosmetics point', 'HAWA HAIR COLLECTION', 'Kwayu cosmetics', 'My supplier', 'Wawa cosmetics']);

    $kwayu = BusinessContext::run($b, fn () => DB::table('suppliers')->where('name', 'Kwayu cosmetics')->value('id'));
    $linked = BusinessContext::run($b, fn () => DB::table('purchases')->where('supplier_id', $kwayu)->pluck('supplier_name')->unique()->values()->all());
    expect($linked)->toBe(['Kwayu cosmetics'])
        ->and(BusinessContext::run($b, fn () => DB::table('purchases')->where('supplier_id', $kwayu)->count()))->toBe(3)
        ->and(BusinessContext::run($b, fn () => DB::table('purchases')->whereNotNull('supplier_name')->whereNull('supplier_id')->count()))->toBe(0);

    // Again: nothing left to link.
    $this->artisan('suppliers:from-purchases', ['--business' => $slug, '--commit' => true])
        ->expectsOutputToContain('no purchases with a typed supplier name')->assertSuccessful();
    expect($suppliers())->toHaveCount(5);
});

it('reuses an existing supplier of the same name and warns about a merge with no purchases', function () {
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $product = svStocked($admin, $shop, 'Shampoo', 1, 100);
    $existing = $this->postJson('/api/v1/suppliers', ['name' => 'Wawa Cosmetics', 'contact_phone' => '0754000111'])->json('data.id');
    $this->postJson('/api/v1/purchases', ['purchase_date' => today()->toDateString(), 'location_id' => $shop,
        'supplier_name' => 'wawa cosmetics', 'items' => [['product_id' => $product, 'quantity' => 1, 'unit_cost' => 90]]])->assertCreated();
    $slug = DB::table('businesses')->where('id', $b->id)->value('slug');

    $this->artisan('suppliers:from-purchases', ['--business' => $slug, '--merge' => ['Nobody=Somebody'], '--commit' => true])
        ->expectsOutputToContain('No purchase has the name "nobody"')->assertSuccessful();
    expect(BusinessContext::run($b, fn () => DB::table('suppliers')->count()))->toBe(1)
        ->and(BusinessContext::run($b, fn () => DB::table('purchases')->whereNotNull('supplier_name')->value('supplier_id')))->toBe($existing);
});
