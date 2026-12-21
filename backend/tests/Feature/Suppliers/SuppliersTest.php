<?php

use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;

/* Suppliers: CRUD in settings, picked on the purchase form (retail and stationery). */

require_once __DIR__.'/../Stationery/stationery_helpers.php';

it('adds, lists, edits and deletes suppliers, with unique names', function () {
    stHeaders(User::factory()->admin()->create(['business_id' => 1]));
    $name = 'Kariakoo Paper '.uniqid();

    $id = $this->postJson('/api/v1/suppliers', ['name' => "  {$name}  ", 'contact_phone' => '0754 123 456', 'location' => 'Kariakoo, Dar es Salaam'])
        ->assertCreated()->assertJsonPath('data.name', $name)->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.purchases_count', 0)->json('data.id');
    $this->postJson('/api/v1/suppliers', ['name' => strtoupper($name)])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/suppliers', ['name' => 'X '.uniqid(), 'contact_phone' => 'call me'])->assertUnprocessable()->assertJsonValidationErrors('contact_phone');
    $this->postJson('/api/v1/suppliers', [])->assertUnprocessable()->assertJsonValidationErrors('name');

    $this->putJson("/api/v1/suppliers/{$id}", ['location' => 'Mbagala', 'is_active' => false])->assertOk()
        ->assertJsonPath('data.location', 'Mbagala')->assertJsonPath('data.is_active', false)->assertJsonPath('data.name', $name);
    expect(collect($this->getJson('/api/v1/suppliers')->assertOk()->json('data'))->pluck('id'))->toContain($id)
        ->and(collect($this->getJson('/api/v1/suppliers?active=1')->json('data'))->pluck('id'))->not->toContain($id);

    $this->deleteJson("/api/v1/suppliers/{$id}")->assertNoContent();
    expect(BusinessContext::run(1, fn () => DB::table('suppliers')->where('id', $id)->exists()))->toBeFalse();
});

it('keeps writes to suppliers.manage; the list is open to anyone recording purchases', function () {
    [$b, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $this->postJson('/api/v1/suppliers', ['name' => 'Mzizima Stationers'])->assertCreated();

    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    stHeaders($seller);
    $this->getJson('/api/v1/suppliers?active=1')->assertOk()->assertJsonPath('data.0.name', 'Mzizima Stationers')
        ->assertJsonMissingPath('data.0.purchases_count');
    $this->postJson('/api/v1/suppliers', ['name' => 'Other'])->assertForbidden()->assertJsonPath('permission', 'suppliers.manage');
});

it('records a purchase from a listed supplier, keeps its name, and then refuses to delete it', function () {
    [, $admin, $shop] = svBusiness();
    stHeaders($admin);
    $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'Mzizima Stationers', 'contact_phone' => '0713000111'])->json('data.id');
    $product = svStocked($admin, $shop, 'Pen', 1, 100);

    $purchase = $this->postJson('/api/v1/purchases', ['purchase_date' => today()->toDateString(), 'location_id' => $shop,
        'supplier_id' => $supplier, 'supplier_name' => 'ignored', 'items' => [['product_id' => $product, 'quantity' => 10, 'unit_cost' => 90]]])
        ->assertCreated()->assertJsonPath('data.supplier_id', $supplier)->assertJsonPath('data.supplier_name', 'Mzizima Stationers');
    $this->getJson('/api/v1/purchases/'.$purchase->json('data.id'))->assertOk()->assertJsonPath('data.supplier_name', 'Mzizima Stationers');

    // A typed name without a supplier still works.
    $this->postJson('/api/v1/purchases', ['purchase_date' => today()->toDateString(), 'location_id' => $shop,
        'supplier_name' => 'Street vendor', 'items' => [['product_id' => $product, 'quantity' => 1, 'unit_cost' => 90]]])
        ->assertCreated()->assertJsonPath('data.supplier_id', null)->assertJsonPath('data.supplier_name', 'Street vendor');

    $this->getJson('/api/v1/suppliers')->assertJsonPath('data.0.purchases_count', 1);
    $this->deleteJson("/api/v1/suppliers/{$supplier}")->assertUnprocessable()
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'Deactivate it instead'));

    // An inactive supplier cannot be picked.
    $this->putJson("/api/v1/suppliers/{$supplier}", ['is_active' => false])->assertOk();
    $this->postJson('/api/v1/purchases', ['purchase_date' => today()->toDateString(), 'location_id' => $shop,
        'supplier_id' => $supplier, 'items' => [['product_id' => $product, 'quantity' => 1, 'unit_cost' => 90]]])
        ->assertUnprocessable()->assertJsonValidationErrors('supplier_id');
});

it('does not let one business see or change another business\'s supplier', function () {
    [, $admin] = svBusiness();
    stHeaders($admin);
    $theirs = $this->postJson('/api/v1/suppliers', ['name' => 'Private Supplier'])->json('data.id');

    stHeaders(User::factory()->admin()->create(['business_id' => 1]));
    expect(collect($this->getJson('/api/v1/suppliers')->json('data'))->pluck('id'))->not->toContain($theirs);
    $this->putJson("/api/v1/suppliers/{$theirs}", ['name' => 'Taken'])->assertNotFound();
    $this->deleteJson("/api/v1/suppliers/{$theirs}")->assertNotFound();
});
