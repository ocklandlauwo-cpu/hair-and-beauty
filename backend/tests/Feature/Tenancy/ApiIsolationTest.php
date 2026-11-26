<?php

use App\Models\Business;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/** Create business B with one of everything, plus a B admin. */
function apiIsolationFixtures(): array
{
    $b = Business::create(['name' => 'Iso Biz', 'slug' => 'iso-'.uniqid(), 'industry' => 'retail']);
    $tag = 'ISO'.uniqid();

    $f = BusinessContext::run($b, function () use ($b, $tag) {
        $now = now();
        $admin = User::factory()->admin()->create(['business_id' => $b->id]);
        $locId = DB::table('locations')->insertGetId(['name' => "{$tag}Loc", 'type' => 'shop', 'geofence_radius_m' => 100, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $catId = DB::table('categories')->insertGetId(['name' => "{$tag}Cat", 'created_at' => $now, 'updated_at' => $now]);
        $prodId = DB::table('products')->insertGetId(['category_id' => $catId, 'name' => "{$tag}Prod", 'wholesale_price' => 100, 'retail_price' => 150, 'created_at' => $now, 'updated_at' => $now]);
        $clientId = DB::table('clients')->insertGetId(['name' => "{$tag}Client", 'phone' => '0700'.random_int(100000, 999999), 'location_id' => $locId, 'created_at' => $now, 'updated_at' => $now]);
        $saleId = DB::table('sales')->insertGetId(['location_id' => $locId, 'sold_by' => $admin->id, 'payment_method' => 'nmb', 'total_amount' => 100, 'discount_amount' => 0, 'sale_date' => today(), 'created_at' => $now, 'updated_at' => $now]);
        $expenseId = DB::table('expenses')->insertGetId(['location_id' => $locId, 'category' => 'rent', 'amount' => 500, 'expense_date' => today(), 'recorded_by' => $admin->id, 'notes' => "{$tag}Expense", 'created_at' => $now, 'updated_at' => $now]);
        $newsId = DB::table('news')->insertGetId(['title' => "{$tag}News", 'body' => 'x', 'created_by' => $admin->id, 'is_published' => true, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now]);

        return compact('admin', 'locId', 'catId', 'prodId', 'clientId', 'saleId', 'expenseId', 'newsId');
    });

    return $f + ['business' => $b, 'tag' => $tag];
}

beforeEach(function () {
    $this->f = apiIsolationFixtures();
    Sanctum::actingAs(User::factory()->admin()->create());
});

it('returns 404 for another business product and sale', function () {
    $this->getJson("/api/v1/products/{$this->f['prodId']}")->assertNotFound();
    $this->getJson("/api/v1/sales/{$this->f['saleId']}")->assertNotFound();
    $this->getJson("/api/v1/expenses/{$this->f['expenseId']}")->assertNotFound();
});

it('does not list another business data', function () {
    foreach (['products', 'categories', 'locations', 'expenses', 'news', 'clients', 'sales'] as $path) {
        $response = $this->getJson("/api/v1/{$path}?per_page=500")->assertOk();
        expect($response->getContent())->not->toContain($this->f['tag'], "leak in /{$path}");
    }
});

it('cannot update or delete another business product', function () {
    $this->putJson("/api/v1/products/{$this->f['prodId']}", ['name' => 'Hijacked'])->assertNotFound();
    $this->deleteJson("/api/v1/products/{$this->f['prodId']}")->assertNotFound();
    $this->putJson("/api/v1/clients/{$this->f['clientId']}", ['name' => 'Hijacked'])->assertNotFound();

    BusinessContext::run($this->f['business'], function () {
        expect(DB::table('products')->where('id', $this->f['prodId'])->value('name'))->toBe("{$this->f['tag']}Prod")
            ->and(DB::table('clients')->where('id', $this->f['clientId'])->value('name'))->toBe("{$this->f['tag']}Client");
    });
});

it('rejects a sale at another business location', function () {
    $this->postJson('/api/v1/sales', [
        'location_id' => $this->f['locId'],
        'payment_method' => 'nmb',
        'sale_date' => today()->toDateString(),
        'items' => [['product_id' => $this->f['prodId'], 'quantity' => 1]],
    ])->assertStatus(422)->assertJsonValidationErrors('location_id');
});

it('rejects creating or updating a user with another business location', function () {
    $this->postJson('/api/v1/users', [
        'name' => 'X', 'email' => uniqid().'@iso.test', 'password' => 'password123',
        'role' => 'seller', 'location_id' => $this->f['locId'],
    ])->assertStatus(422)->assertJsonValidationErrors('location_id');

    $own = User::factory()->seller()->create();
    $this->putJson("/api/v1/users/{$own->id}", ['location_id' => $this->f['locId']])
        ->assertStatus(422)->assertJsonValidationErrors('location_id');
});
