<?php

use App\Models\Business;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ViewsTest.php';

it('stores quantities as numeric(12,3)', function (string $table, string $column) {
    $col = DB::selectOne(
        'SELECT data_type, numeric_precision, numeric_scale FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
        [$table, $column]
    );

    expect($col->data_type)->toBe('numeric')
        ->and((int) $col->numeric_precision)->toBe(12)
        ->and((int) $col->numeric_scale)->toBe(3);
})->with([
    ['purchase_items', 'quantity'],
    ['stock_movements', 'quantity'],
    ['distribution_items', 'quantity_sent'],
    ['distribution_items', 'quantity_received'],
    ['sale_items', 'quantity'],
    ['saloon_sales', 'product_quantity'],
    ['products', 'wholesale_threshold'],
]);

it('defaults products to piece and rejects unknown measures', function () {
    $f = seedViewTestData();

    expect(DB::table('products')->where('id', $f['prodId'])->value('measure'))->toBe('piece');

    $insert = fn (string $measure) => DB::table('products')->insert([
        'category_id' => $f['catId'], 'name' => 'M'.uniqid(), 'measure' => $measure,
        'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $f['now'], 'updated_at' => $f['now'],
    ]);

    $insert('kg');
    expect(fn () => $insert('gram'))->toThrow(QueryException::class);
});

it('sums fractional movements to exactly zero', function () {
    $f = seedViewTestData();
    DB::table('products')->where('id', $f['prodId'])->update(['measure' => 'kg']);

    foreach ([10, -0.5, -0.25, -0.125, -9.125] as $qty) {
        DB::table('stock_movements')->insert([
            'product_id' => $f['prodId'], 'location_id' => $f['locId'], 'movement_type' => 'purchase',
            'quantity' => $qty, 'reference_type' => 'purchase', 'reference_id' => 1, 'unit_cost' => 50,
            'performed_by' => $f['userId'], 'created_at' => $f['now'],
        ]);
    }

    $row = DB::table('v_current_stock')->where('product_id', $f['prodId'])->where('location_id', $f['locId'])->first();
    expect($row->current_stock)->toBe('0.000')
        ->and($row->measure)->toBe('kg')
        ->and(DB::selectOne('SELECT fn_get_stock(?, ?) AS s', [$f['prodId'], $f['locId']])->s)->toBe('0.000');
});

it('keeps the views security_invoker', function () {
    foreach (['v_current_stock', 'v_expiry_alerts', 'v_low_stock_alerts'] as $view) {
        $opts = DB::selectOne('SELECT reloptions FROM pg_class WHERE relname = ?', [$view])->reloptions;
        expect($opts)->toContain('security_invoker=true');
    }
});

it('does not switch measured_products on for business 1', function () {
    expect(Business::MODULES)->toContain('measured_products')
        ->and(Business::findOrFail(1)->modules)->not->toContain('measured_products');
});
