<?php

use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

/* Product migration: existing products with their current stock, from Excel or typed. */

require_once __DIR__.'/../Stationery/stationery_helpers.php';

function pmRows(): array
{
    return [
        ['name' => 'Shampoo 500ml', 'category' => 'Hair Care', 'quantity' => '24', 'purchase_price' => '4,500', 'wholesale_price' => '5500', 'retail_price' => '6000', 'wholesale_threshold' => '12'],
        ['name' => 'Comb', 'category' => 'hair care', 'quantity' => '', 'purchase_price' => '', 'wholesale_price' => '', 'retail_price' => '', 'wholesale_threshold' => ''],
        ['name' => 'Wig Cap', 'category' => 'Accessories', 'quantity' => 10, 'purchase_price' => 300, 'wholesale_price' => 450, 'retail_price' => 500, 'wholesale_threshold' => null],
    ];
}

it('previews without writing: empty numbers are 0, an empty wholesale quantity is the default', function () {
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $data = $this->postJson('/api/v1/products/migrate', ['dry_run' => true, 'rows' => pmRows()])->assertOk()->json('data');

    expect($data['new'])->toBe(3)->and($data['errors'])->toBe(0)->and($data['location']['id'])->toBe($shop)
        ->and($data['new_categories'])->toBe(['Hair Care', 'Accessories'])
        ->and($data['rows'][0])->toMatchArray(['purchase_price' => '4500.00', 'quantity' => '24.000', 'wholesale_threshold' => 12])
        ->and($data['rows'][1])->toMatchArray(['quantity' => '0.000', 'purchase_price' => '0.00', 'retail_price' => '0.00', 'wholesale_threshold' => 12])
        ->and($data['rows'][1]['warnings'])->toContain('A selling price is 0: set it before selling.')
        ->and(BusinessContext::run($b, fn () => DB::table('products')->count()))->toBe(0);
});

it('imports products, matches categories ignoring case, and places the stock at its cost', function () {
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $this->postJson('/api/v1/categories', ['name' => 'Accessories'])->assertCreated();

    $this->postJson('/api/v1/products/migrate', ['dry_run' => false, 'rows' => pmRows()])->assertCreated()
        ->assertJsonPath('data.created', 3)->assertJsonPath('data.new_categories', ['Hair Care']);

    $products = BusinessContext::run($b, fn () => DB::table('products')->join('categories as c', 'c.id', '=', 'products.category_id')
        ->orderBy('products.id')->get(['products.id', 'products.name', 'c.name as category', 'products.retail_price', 'products.wholesale_price',
            'products.wholesale_threshold', 'products.latest_cost', 'products.avg_cost']));
    expect($products->pluck('category')->all())->toBe(['Hair Care', 'Hair Care', 'Accessories'])
        ->and(BusinessContext::run($b, fn () => DB::table('categories')->count()))->toBe(2)
        ->and((float) $products[0]->latest_cost)->toBe(4500.0)->and((float) $products[0]->avg_cost)->toBe(4500.0)
        ->and((float) $products[1]->retail_price)->toBe(0.0)->and((float) $products[1]->wholesale_threshold)->toBe(12.0)
        ->and(svStock($b, $products[0]->id))->toBe(24.0)
        ->and(svStock($b, $products[1]->id))->toBe(0.0);
    $move = BusinessContext::run($b, fn () => DB::table('stock_movements')->where('product_id', $products[0]->id)->first());
    expect($move->movement_type)->toBe('adjustment')->and((int) $move->location_id)->toBe($shop)
        ->and((float) $move->unit_cost)->toBe(4500.0)->and($move->notes)->toBe('Opening stock (product migration)');
});

it('skips products that already exist, refuses a name twice in the file, and imports nothing on errors', function () {
    [$b, $admin] = svBusiness();
    stHeaders($admin);
    $this->postJson('/api/v1/products/migrate', ['dry_run' => false, 'rows' => [pmRows()[0]]])->assertCreated();

    $rows = [['name' => 'SHAMPOO 500ML', 'category' => 'Hair Care', 'quantity' => 5], ['name' => 'Gel', 'category' => 'Hair Care'], ['name' => 'gel', 'category' => 'Hair Care']];
    $data = $this->postJson('/api/v1/products/migrate', ['dry_run' => true, 'rows' => $rows])->assertOk()->json('data');
    expect(array_column($data['rows'], 'status'))->toBe(['skip', 'new', 'error'])
        ->and($data['rows'][2]['errors'])->toBe(['Same name as line 2.']);

    $this->postJson('/api/v1/products/migrate', ['dry_run' => false, 'rows' => $rows])->assertUnprocessable()->assertJsonPath('data.errors', 1);
    expect(BusinessContext::run($b, fn () => DB::table('products')->count()))->toBe(1);

    // Without the repeated line: Gel is created, the existing shampoo is untouched (no extra stock).
    $this->postJson('/api/v1/products/migrate', ['dry_run' => false, 'rows' => array_slice($rows, 0, 2)])->assertCreated()
        ->assertJsonPath('data.created', 1)->assertJsonPath('data.skipped', 1);
    $shampoo = BusinessContext::run($b, fn () => DB::table('products')->where('name', 'Shampoo 500ml')->value('id'));
    expect(svStock($b, $shampoo))->toBe(24.0);
    $this->postJson('/api/v1/products/migrate', ['dry_run' => false, 'rows' => [$rows[0]]])->assertUnprocessable()->assertJsonValidationErrors('rows');
});

it('checks the numbers and the names on each line', function () {
    [, $admin] = svBusiness();
    stHeaders($admin);
    $data = $this->postJson('/api/v1/products/migrate', ['dry_run' => true, 'rows' => [
        ['name' => '', 'category' => 'A'],
        ['name' => 'X', 'category' => ''],
        ['name' => 'Y', 'category' => 'A', 'quantity' => '2.5'],
        ['name' => 'Z', 'category' => 'A', 'retail_price' => 'abc', 'wholesale_threshold' => '-3'],
    ]])->assertOk()->json('data');
    expect($data['errors'])->toBe(4)
        ->and($data['rows'][0]['errors'])->toBe(['Product name is empty.'])
        ->and($data['rows'][1]['errors'])->toBe(['Category is empty.'])
        ->and($data['rows'][2]['errors'])->toBe(['Stock quantity must be a whole number.'])
        ->and($data['rows'][3]['errors'])->toBe(['Retail price must be a number of 0 or more.', 'Wholesale quantity must be a whole number of 1 or more.']);
});

it('needs the product, price and stock permissions, and a place when there are several', function () {
    [$b, , $shop] = svBusiness();
    $role = BusinessContext::run($b, fn () => Role::create(['name' => 'Cat '.uniqid(), 'base_role' => 'admin', 'permissions' => ['products.manage', 'products.set_prices'], 'is_builtin' => false]));
    stHeaders(User::factory()->admin()->create(['business_id' => $b->id, 'role_id' => $role->id]));
    $this->postJson('/api/v1/products/migrate', ['dry_run' => true, 'rows' => pmRows()])->assertForbidden()->assertJsonPath('permission', 'stock.adjust');
    stHeaders(User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]));
    $this->postJson('/api/v1/products/migrate', ['dry_run' => true, 'rows' => pmRows()])->assertForbidden();

    // Business 1 has a store and several shops: the place must be chosen.
    stHeaders(User::factory()->admin()->create(['business_id' => 1]));
    $this->postJson('/api/v1/products/migrate', ['dry_run' => true, 'rows' => pmRows()])->assertUnprocessable()->assertJsonValidationErrors('location_id');
    $store = BusinessContext::run(1, fn () => DB::table('locations')->where('type', 'store')->where('is_active', true)->value('id'));
    $this->postJson('/api/v1/products/migrate', ['dry_run' => true, 'location_id' => $store, 'rows' => [['name' => 'Migration Test '.uniqid(), 'category' => 'Hair']]])
        ->assertOk()->assertJsonPath('data.location.id', $store)->assertJsonPath('data.new', 1);
});
