<?php

use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\RequireModule;
use App\Mail\WeeklyReportMail;
use App\Models\Business;
use App\Models\Category;
use App\Models\Location;
use App\Models\Plan;
use App\Models\Product;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\BusinessDefaults;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

/**
 * The exact gates of every gated business route (URI without the api/v1 prefix).
 * Module gates run before feature gates. Every other business route has none.
 */
function gatingExpected(): array
{
    $bank = ['feature:bank_cash'];
    $dist = ['module:distribution'];
    $saloon = ['module:saloon_center'];
    $asked = ['feature:asked_products'];
    $charts = ['feature:branch_comparison'];
    $clients = ['module:customers'];

    return [
        'GET bank/summary' => $bank,
        'GET bank/transactions' => $bank,
        'POST bank-deposits' => $bank,
        'DELETE bank-deposits/{bankDeposit}' => $bank,
        'POST bank-manual-deposits' => $bank,
        'POST bank-withdrawals' => $bank,
        'GET purchases/forecast' => ['feature:purchase_forecast'],
        'GET distributions/suggested-movements' => [...$dist, 'feature:branch_transfers'],
        'GET distributions/pending' => $dist,
        'GET distributions' => $dist,
        'GET distributions/{distribution}' => $dist,
        'POST distributions' => $dist,
        'POST distributions/{distribution}/confirm' => $dist,
        'POST distributions/{distribution}/revert' => $dist,
        'POST distributions/{distribution}/cancel' => $dist,
        'GET attendance' => ['module:attendance', 'feature:attendance'],
        'POST attendance' => ['module:attendance', 'feature:attendance'],
        'GET charts/sales-by-location' => $charts,
        'GET charts/profit-by-location' => $charts,
        'GET charts/purchases-by-month' => $charts,
        'GET reports/weekly' => ['feature:excel_pdf_reports'],
        'GET reports/monthly' => ['feature:excel_pdf_reports'],
        'GET ai-reports/fastest-products' => ['feature:ai_reports'],
        'GET ai-reports/top-clients' => ['module:customers', 'feature:ai_reports'],
        'GET stock/alerts/slow' => ['feature:ai_reports'],
        'GET asked-products' => $asked,
        'POST asked-products' => $asked,
        'DELETE asked-products/{asked_product}' => $asked,
        'POST asked-products/{askedProduct}/increment' => $asked,
        'GET clients' => $clients,
        'POST clients' => $clients,
        'PUT clients/{client}' => $clients,
        'PATCH clients/{client}' => $clients,
        'DELETE clients/{client}' => $clients,
        'POST sms/customers' => $clients,
        'GET saloon-services' => $saloon,
        'POST saloon-services' => $saloon,
        'PUT saloon-services/{saloon_service}' => $saloon,
        'PATCH saloon-services/{saloon_service}' => $saloon,
        'DELETE saloon-services/{saloon_service}' => $saloon,
        'GET saloon-sales' => $saloon,
        'POST saloon-sales' => $saloon,
        'GET saloon-tools' => $saloon,
        'POST saloon-tools' => $saloon,
        'GET stock/alerts/expiry' => ['module:expiry_tracking'],
    ];
}

/** @return array<string, string[]> "METHOD uri" → its feature/module middleware, for every business route */
function gatingActual(): array
{
    $out = [];
    foreach (Route::getRoutes() as $route) {
        $mw = $route->gatherMiddleware();
        // Stationery-only routes are refused to these retail businesses by type, not by plan;
        // their module gates are covered by the stationery tests (e.g. StationeryOrdersTest).
        if (! in_array('business-access', $mw, true) || in_array('business-type:stationery', $mw, true)) {
            continue;
        }
        $gates = array_values(array_filter($mw, fn ($m) => is_string($m) && (str_starts_with($m, 'feature:') || str_starts_with($m, 'module:'))));
        $uri = substr($route->uri(), strlen('api/v1/'));
        foreach ($route->methods() as $method) {
            if ($method !== 'HEAD') {
                $out["{$method} {$uri}"] = $gates;
            }
        }
    }

    return $out;
}

function gatingBusiness(string $planCode, array $modules = []): Business
{
    return Business::create([
        'name' => 'Gate Biz', 'slug' => 'gate-'.uniqid(), 'industry' => 'retail',
        'owner_name' => 'O', 'is_active' => true, 'modules' => $modules,
        'plan_id' => Plan::where('code', $planCode)->value('id'),
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
}

function gatingAdmin(Business $b): User
{
    return User::factory()->admin()->create(['business_id' => $b->id]);
}

/**
 * A store, two shops (Alpha, Beta) and one product (wholesale 100 from 5 units, retail 150), plus
 * the new-business defaults (a sale needs one of the business's active payment methods).
 */
function gatingFixtures(Business $b): array
{
    return BusinessContext::run($b, function () {
        BusinessDefaults::seed();
        $store = Location::create(['name' => 'Gate Store', 'type' => 'store', 'is_active' => true]);
        $alpha = Location::create(['name' => 'Alpha Shop', 'type' => 'shop', 'is_active' => true]);
        $beta = Location::create(['name' => 'Beta Shop', 'type' => 'shop', 'is_active' => true]);
        $cat = Category::create(['name' => 'Gate Cat']);
        $product = Product::create([
            'category_id' => $cat->id, 'name' => 'Gate Product', 'wholesale_price' => 100,
            'retail_price' => 150, 'wholesale_threshold' => 5,
        ]);

        return ['store' => $store->id, 'alpha' => $alpha->id, 'beta' => $beta->id, 'product' => $product->id];
    });
}

function gatingUri(string $uri): string
{
    return '/api/v1/'.preg_replace('/\{[^}]+\}/', '999999999', $uri);
}

// ── Route mapping ────────────────────────────────────────────────────────────

it('gates exactly the mapped business routes, module before feature', function () {
    $actual = gatingActual();
    $expected = gatingExpected();

    foreach ($expected as $key => $gates) {
        expect($actual)->toHaveKey($key);
        expect($actual[$key])->toBe($gates, $key);
    }
    foreach ($actual as $key => $gates) {
        if (! array_key_exists($key, $expected)) {
            expect($gates)->toBe([], "{$key} should not be gated");
        }
    }

    // Sales records stay on every plan.
    expect($actual['GET reports/sales'])->toBe([]);
});

it('refuses a Starter business with no modules on every unbound gated route', function () {
    $admin = gatingAdmin(gatingBusiness('starter'));
    Sanctum::actingAs($admin);

    foreach (gatingExpected() as $key => $gates) {
        [$method, $uri] = explode(' ', $key, 2);
        if (str_contains($uri, '{')) {
            continue; // bound routes resolve the model first (404 here); the mapping test pins their gates
        }

        $response = $this->json($method, '/api/v1/'.$uri);
        [$kind, $name] = explode(':', $gates[0]);

        $response->assertStatus(403);
        if ($kind === 'module') {
            expect($response->json())->toBe([
                'code' => 'module_disabled', 'module' => $name,
                'message' => 'This module is not enabled for your business.',
            ], $key);
        } else {
            expect($response->json('code'))->toBe('plan_feature_locked', $key)
                ->and($response->json('feature'))->toBe($name, $key)
                ->and($response->json('required_plan'))->toBe(Plan::where('is_active', true)->orderBy('monthly_price')->get()
                ->first(fn ($p) => in_array($name, $p->features ?? [], true))->name, $key)
                ->and($response->json('message'))->toBe("Available on {$response->json('required_plan')} plan — contact Biashara Kidigit.");
        }
    }
});

it('refuses a bound gated route for a record of the business itself', function () {
    $b = gatingBusiness('starter');
    $f = gatingFixtures($b);
    $clientId = BusinessContext::run($b, fn () => DB::table('clients')->insertGetId([
        'name' => 'Gate Client', 'phone' => '0700'.random_int(100000, 999999), 'location_id' => $f['alpha'],
        'created_at' => now(), 'updated_at' => now(),
    ]));
    Sanctum::actingAs(gatingAdmin($b));

    $this->deleteJson("/api/v1/clients/{$clientId}")->assertStatus(403)->assertJsonPath('code', 'module_disabled');
    expect(BusinessContext::run($b, fn () => DB::table('clients')->where('id', $clientId)->exists()))->toBeTrue();
});

it('checks the plan feature once the module is ticked', function () {
    Sanctum::actingAs(gatingAdmin(gatingBusiness('starter', ['attendance', 'customers', 'distribution'])));

    $this->getJson('/api/v1/attendance')->assertStatus(403)
        ->assertJson(['code' => 'plan_feature_locked', 'feature' => 'attendance', 'required_plan' => 'Business']);
    $this->getJson('/api/v1/ai-reports/top-clients')->assertStatus(403)
        ->assertJson(['code' => 'plan_feature_locked', 'feature' => 'ai_reports', 'required_plan' => 'Professional']);
    $this->getJson('/api/v1/distributions/suggested-movements')->assertStatus(403)
        ->assertJson(['code' => 'plan_feature_locked', 'feature' => 'branch_transfers']);

    $this->getJson('/api/v1/clients')->assertOk();
    $this->getJson('/api/v1/distributions')->assertOk();
});

it('a Business plan without the attendance module is refused attendance', function () {
    Sanctum::actingAs(gatingAdmin(gatingBusiness('business')));

    $this->getJson('/api/v1/attendance')->assertStatus(403)
        ->assertJson(['code' => 'module_disabled', 'module' => 'attendance']);
    $this->getJson('/api/v1/bank/summary')->assertOk();
});

// ── Review Focus 1: Hair & Beauty keeps everything ──────────────────────────

it('lets a business-1 admin through every gated route', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    foreach (array_keys(gatingExpected()) as $key) {
        [$method, $uri] = explode(' ', $key, 2);

        // Each request in its own savepoint: a request that fails in SQL (e.g. the
        // pre-existing purchases-by-month 500) must not abort the test transaction.
        DB::beginTransaction();
        $response = $this->json($method, gatingUri($uri));
        DB::rollBack();

        $code = json_decode((string) $response->getContent(), true)['code'] ?? null; // PDFs are not JSON
        expect($code)->not->toBeIn(['plan_feature_locked', 'module_disabled'], $key);
        expect($response->status())->not->toBe(403, "{$key}: ".substr((string) $response->getContent(), 0, 300));
    }

    $this->getJson('/api/v1/dashboard?location_id=all')->assertOk();
});

// ── Super admin ─────────────────────────────────────────────────────────────

it('lets a super admin pass the gates', function () {
    $super = User::factory()->superAdmin()->create();
    $next = fn () => response('passed');

    foreach ([[new RequireFeature, 'bank_cash'], [new RequireModule, 'customers']] as [$mw, $key]) {
        $request = Request::create('/api/v1/x');
        $request->setUserResolver(fn () => $super);
        expect($mw->handle($request, $next, $key)->getContent())->toBe('passed');
    }

    Sanctum::actingAs($super);
    foreach (['/api/v1/clients', '/api/v1/bank/summary'] as $uri) {
        expect($this->getJson($uri)->json('code'))->not->toBeIn(['plan_feature_locked', 'module_disabled']);
    }
});

// ── In-controller cases ─────────────────────────────────────────────────────

it('refuses a shop-to-shop distribution without branch_transfers, but allows store to shop', function () {
    $b = gatingBusiness('starter', ['distribution']);
    $f = gatingFixtures($b);
    Sanctum::actingAs(gatingAdmin($b));
    $item = ['product_id' => $f['product'], 'quantity_sent' => 1];

    $this->postJson('/api/v1/distributions', [
        'from_location_id' => $f['alpha'], 'to_location_id' => $f['beta'],
        'distributed_at' => now()->toDateString(), 'items' => [$item],
    ])->assertStatus(403)->assertJson(['code' => 'plan_feature_locked', 'feature' => 'branch_transfers', 'required_plan' => 'Business']);

    $this->postJson('/api/v1/distributions', [
        'to_location_id' => $f['beta'], 'distributed_at' => now()->toDateString(), 'items' => [$item],
        'notes' => 'store default',
    ])->assertCreated();

    $this->postJson('/api/v1/distributions', [
        'from_location_id' => $f['store'], 'to_location_id' => $f['alpha'],
        'distributed_at' => now()->toDateString(), 'items' => [$item], 'notes' => 'explicit store',
    ])->assertStatus(422); // passes the gate; refused only for lack of store stock
});

it('rejects client_id on a sale without the customers module and sells retail without wholesale_tier', function () {
    $b = gatingBusiness('starter');
    $f = gatingFixtures($b);
    $clientId = BusinessContext::run($b, fn () => DB::table('clients')->insertGetId([
        'name' => 'Gate Client', 'phone' => '0700'.random_int(100000, 999999), 'location_id' => $f['alpha'],
        'created_at' => now(), 'updated_at' => now(),
    ]));
    Sanctum::actingAs(gatingAdmin($b));
    $sale = ['location_id' => $f['alpha'], 'payment_method' => 'cash', 'sale_date' => now()->toDateString(),
        'items' => [['product_id' => $f['product'], 'quantity' => 10]]];

    $this->postJson('/api/v1/sales', $sale + ['client_id' => $clientId])->assertStatus(403)
        ->assertJson(['code' => 'module_disabled', 'module' => 'customers']);

    $id = $this->postJson('/api/v1/sales', $sale)->assertCreated()->json('data.id');
    $line = BusinessContext::run($b, fn () => DB::table('sale_items')->where('sale_id', $id)->first());
    expect((float) $line->unit_price)->toBe(150.0)->and($line->price_tier)->toBe('retail');
});

it('sells at wholesale and accepts client_id when both modules are ticked', function () {
    $b = gatingBusiness('starter', ['customers', 'wholesale_tier']);
    $f = gatingFixtures($b);
    $clientId = BusinessContext::run($b, fn () => DB::table('clients')->insertGetId([
        'name' => 'Gate Client', 'phone' => '0700'.random_int(100000, 999999), 'location_id' => $f['alpha'],
        'created_at' => now(), 'updated_at' => now(),
    ]));
    Sanctum::actingAs(gatingAdmin($b));

    $id = $this->postJson('/api/v1/sales', ['location_id' => $f['alpha'], 'payment_method' => 'cash',
        'sale_date' => now()->toDateString(), 'client_id' => $clientId,
        'items' => [['product_id' => $f['product'], 'quantity' => 10]]])->assertCreated()->json('data.id');

    $line = BusinessContext::run($b, fn () => DB::table('sale_items')->where('sale_id', $id)->first());
    expect((float) $line->unit_price)->toBe(100.0)->and($line->price_tier)->toBe('wholesale');
});

it('ignores batch expiry fields without expiry_tracking', function () {
    $b = gatingBusiness('starter');
    $f = gatingFixtures($b);
    Sanctum::actingAs(gatingAdmin($b));
    $expiry = now()->addMonths(6)->toDateString();

    $purchaseId = $this->postJson('/api/v1/purchases', [
        'location_id' => $f['alpha'], // no distribution module: a shop must be named
        'purchase_date' => now()->toDateString(),
        'items' => [['product_id' => $f['product'], 'quantity' => 3, 'unit_cost' => 50, 'batch_number' => 'GB-1', 'expiry_date' => $expiry]],
    ])->assertCreated()->json('data.id');

    $this->postJson("/api/v1/products/{$f['product']}/batches", ['batch_number' => 'GB-2', 'expiry_date' => 'not-a-date'])
        ->assertCreated()->assertJsonPath('data.expiry_date', null);

    $this->postJson("/api/v1/purchases/{$purchaseId}/items", [
        'product_id' => $f['product'], 'quantity' => 1, 'unit_cost' => 50, 'batch_number' => 'GB-3',
        'expiry_date' => $expiry, 'reason' => 'Forgot a line on the invoice',
    ])->assertCreated();

    $batches = BusinessContext::run($b, fn () => DB::table('batches')->where('product_id', $f['product'])->orderBy('batch_number')->get());
    expect($batches->pluck('batch_number')->all())->toBe(['GB-1', 'GB-2', 'GB-3'])
        ->and($batches->pluck('expiry_date')->filter()->all())->toBe([]);
});

it('keeps batch expiry with expiry_tracking', function () {
    $b = gatingBusiness('starter', ['expiry_tracking']);
    $f = gatingFixtures($b);
    Sanctum::actingAs(gatingAdmin($b));
    $expiry = now()->addMonths(6)->toDateString();

    $this->postJson('/api/v1/purchases', [
        'location_id' => $f['alpha'],
        'purchase_date' => now()->toDateString(),
        'items' => [['product_id' => $f['product'], 'quantity' => 3, 'unit_cost' => 50, 'batch_number' => 'GK-1', 'expiry_date' => $expiry]],
    ])->assertCreated();

    expect(BusinessContext::run($b, fn () => DB::table('batches')->where('product_id', $f['product'])->value('expiry_date')))->toStartWith($expiry);
});

// ── Dashboard shop picker ───────────────────────────────────────────────────

it('shows one shop at a time to an admin without consolidated_dashboard', function () {
    $b = gatingBusiness('business');
    $f = gatingFixtures($b);
    $admin = gatingAdmin($b);
    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $f['beta'], 'name' => 'Gate Seller']);
    BusinessContext::run($b, fn () => DB::table('sales')->insert([
        ['location_id' => $f['beta'], 'sold_by' => $seller->id, 'payment_method' => 'cash', 'total_amount' => 700,
            'discount_amount' => 0, 'sale_date' => now()->toDateString(), 'is_reverted' => false, 'created_at' => now(), 'updated_at' => now()],
    ]));
    Sanctum::actingAs($admin);

    // No location_id: the first active shop (by name), plus the shops for the picker.
    $data = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
    expect($data['location_id'])->toBe($f['alpha'])
        ->and($data['shops'])->toBe([['id' => $f['alpha'], 'name' => 'Alpha Shop'], ['id' => $f['beta'], 'name' => 'Beta Shop']])
        ->and($data['sales']['this_month'])->toBe('0.00')
        ->and(array_column($data['sales']['this_month_by_shop'], 'location_id'))->toBe([$f['alpha']])
        // The top-shops ranking stays business-wide.
        ->and(array_column($data['sales']['top_shops_month'], 'name'))->toBe(['Beta Shop']);

    $beta = $this->getJson("/api/v1/dashboard?location_id={$f['beta']}")->assertOk()->json('data');
    expect($beta['location_id'])->toBe($f['beta'])
        ->and($beta['sales']['this_month'])->toBe('700.00')
        ->and($beta['sales']['today'])->toBe('700.00')
        ->and(array_column($beta['sales']['this_month_by_shop'], 'location_id'))->toBe([$f['beta']]);

    $this->getJson('/api/v1/dashboard?location_id=all')->assertStatus(403)
        ->assertJson(['code' => 'plan_feature_locked', 'feature' => 'consolidated_dashboard', 'required_plan' => 'Professional']);

    // Only this business's active shops.
    $this->getJson("/api/v1/dashboard?location_id={$f['store']}")->assertStatus(422);
    $this->getJson('/api/v1/dashboard?location_id=999999999')->assertStatus(422);
});

it('shows all shops by default, or one on request, with consolidated_dashboard', function () {
    $b = gatingBusiness('professional');
    $f = gatingFixtures($b);
    $admin = gatingAdmin($b);
    BusinessContext::run($b, fn () => DB::table('sales')->insert([
        ['location_id' => $f['beta'], 'sold_by' => $admin->id, 'payment_method' => 'cash', 'total_amount' => 700,
            'discount_amount' => 0, 'sale_date' => now()->toDateString(), 'is_reverted' => false, 'created_at' => now(), 'updated_at' => now()],
        ['location_id' => $f['alpha'], 'sold_by' => $admin->id, 'payment_method' => 'cash', 'total_amount' => 300,
            'discount_amount' => 0, 'sale_date' => now()->toDateString(), 'is_reverted' => false, 'created_at' => now(), 'updated_at' => now()],
    ]));
    Sanctum::actingAs($admin);

    foreach (['/api/v1/dashboard', '/api/v1/dashboard?location_id=all'] as $uri) {
        $data = $this->getJson($uri)->assertOk()->json('data');
        expect($data['location_id'])->toBeNull()
            ->and($data['sales']['this_month'])->toBe('1000.00')
            ->and($data['shops'])->toHaveCount(2);
    }

    expect($this->getJson("/api/v1/dashboard?location_id={$f['alpha']}")->assertOk()->json('data.sales.this_month'))->toBe('300.00');
});

// ── Scheduled reports ───────────────────────────────────────────────────────

it('skips scheduled reports for businesses without excel_pdf_reports', function () {
    Mail::fake();
    $starter = gatingBusiness('starter');
    $starter->update(['name' => 'Gate Starter']);
    $pro = gatingBusiness('professional');
    $pro->update(['name' => 'Gate Pro']);
    $sAdmin = User::factory()->admin()->create(['business_id' => $starter->id, 'email' => 's-'.uniqid().'@test.com']);
    $pAdmin = User::factory()->admin()->create(['business_id' => $pro->id, 'email' => 'p-'.uniqid().'@test.com']);

    $this->artisan('reports:send-weekly')
        ->expectsOutputToContain('Gate Pro: weekly report sent to 1 admin(s).')
        ->doesntExpectOutputToContain('Gate Starter')
        ->assertSuccessful();

    Mail::assertSent(WeeklyReportMail::class, fn ($m) => $m->hasTo($pAdmin->email), 1);
    Mail::assertNotSent(WeeklyReportMail::class, fn ($m) => $m->hasTo($sAdmin->email));

    $this->artisan('reports:send-monthly --dry-run')
        ->expectsOutputToContain('Gate Pro: would send monthly report')
        ->doesntExpectOutputToContain('Gate Starter')
        ->assertSuccessful();
});
