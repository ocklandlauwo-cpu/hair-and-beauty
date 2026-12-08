<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Project 5, Task 4: sales of a product sold by measure (kg rice: retail 3000, wholesale 2500,
 * wholesale from 12 kg). Quantities and line totals stay exact decimals end to end.
 */

function msFixtures(string $stock): array
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
    ]);

    $now = now();
    $shop = DB::table('locations')->insertGetId(['name' => 'MSShop'.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
    $cat = DB::table('categories')->insertGetId(['name' => 'MSCat'.uniqid(), 'created_at' => $now, 'updated_at' => $now]);
    $product = DB::table('products')->insertGetId([
        'category_id' => $cat, 'name' => 'Rice '.uniqid(), 'measure' => 'kg',
        'retail_price' => 3000, 'wholesale_price' => 2500, 'wholesale_threshold' => 12,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    app('auth')->forgetGuards();
    $admin = User::factory()->admin()->create();
    Sanctum::actingAs($admin);

    DB::table('stock_movements')->insert([
        'product_id' => $product, 'location_id' => $shop, 'movement_type' => 'purchase', 'quantity' => $stock,
        'reference_type' => 'test', 'reference_id' => 1, 'unit_cost' => 500, 'performed_by' => $admin->id, 'created_at' => $now,
    ]);

    return compact('shop', 'product');
}

function msSell($test, array $f, string $qty)
{
    return $test->postJson('/api/v1/sales', [
        'payment_method' => 'nmb', 'sale_date' => today()->toDateString(), 'location_id' => $f['shop'],
        'items' => [['product_id' => $f['product'], 'quantity' => $qty]],
    ]);
}

it('sells 10 kg in portions with exact totals and leaves exactly zero stock', function () {
    $f = msFixtures('10');

    foreach (['0.5' => '1500.00', '0.25' => '750.00', '0.125' => '375.00', '9.125' => '27375.00'] as $qty => $total) {
        msSell($this, $f, (string) $qty)->assertCreated()->assertJsonPath('data.total_amount', $total);
    }

    $stock = DB::table('v_current_stock')->where('product_id', $f['product'])->where('location_id', $f['shop'])->value('current_stock');
    expect($stock)->toBe('0.000');
});

it('stores the exact quantity on the sale line and its stock movement', function () {
    $f = msFixtures('10');

    $id = msSell($this, $f, '0.125')->assertCreated()->json('data.id');

    expect(DB::table('sale_items')->where('sale_id', $id)->value('quantity'))->toBe('0.125')
        ->and(DB::table('stock_movements')->where('reference_type', 'sale')->where('reference_id', $id)->value('quantity'))->toBe('-0.125');
    $this->getJson("/api/v1/sales/{$id}")->assertOk()
        ->assertJsonPath('data.items.0.quantity', '0.125')
        ->assertJsonPath('data.items.0.measure', 'kg');
});

it('keeps 11.999 kg at retail and moves 12 kg to wholesale', function () {
    $f = msFixtures('30');

    $retail = msSell($this, $f, '11.999')->assertCreated()->json('data.id');
    $wholesale = msSell($this, $f, '12')->assertCreated()->json('data.id');

    expect(DB::table('sale_items')->where('sale_id', $retail)->value('price_tier'))->toBe('retail')
        ->and(DB::table('sale_items')->where('sale_id', $wholesale)->value('price_tier'))->toBe('wholesale');
});

it('reports quantity sold as a decimal', function () {
    $f = msFixtures('10');
    msSell($this, $f, '0.5')->assertCreated();
    msSell($this, $f, '0.375')->assertCreated();

    $row = collect($this->getJson('/api/v1/sales/analysis?location_id='.$f['shop'].'&date_from='.today()->toDateString().'&date_to='.today()->toDateString())
        ->assertOk()->json('data'))->firstWhere('product_id', $f['product']);

    expect($row['quantity_sold'])->toBe('0.875')
        ->and($row['measure'])->toBe('kg');
});

it('reverting a fractional sale puts the exact quantity back', function () {
    $f = msFixtures('10');
    $id = msSell($this, $f, '0.125')->assertCreated()->json('data.id');

    $this->postJson("/api/v1/sales/{$id}/revert", ['reason' => 'wrong item'])->assertOk();

    expect(DB::table('stock_movements')->where('movement_type', 'sale_revert')->where('reference_id', $id)->value('quantity'))->toBe('0.125')
        ->and(DB::table('v_current_stock')->where('product_id', $f['product'])->where('location_id', $f['shop'])->value('current_stock'))->toBe('10.000');
});
