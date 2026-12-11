<?php

use App\Models\Business;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\User;
use App\Services\Platform\CreateBusiness;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Project 4, Task 5: per-business payment methods.
 *
 * Business 1 (dev data, pinned to Professional) gets fresh shops per test so report assertions
 * never depend on existing totals; the "last active method" and cross-business tests use a
 * business made by the wizard (exactly the five seeded methods).
 */

function pmPin(): void
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
    ]);
}

function pmAs(User $user): void
{
    app('auth')->forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);
}

function pmShop(int $businessId = 1): int
{
    return BusinessContext::run($businessId, fn () => DB::table('locations')->insertGetId([
        'name' => 'PM Shop '.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

function pmMethod(string $code): PaymentMethod
{
    return BusinessContext::run(1, fn () => PaymentMethod::where('code', $code)->firstOrFail());
}

function pmSetMethod(string $code, array $attrs, int $businessId = 1): void
{
    BusinessContext::run($businessId, fn () => PaymentMethod::where('code', $code)->firstOrFail()->update($attrs));
}

function pmAddMethod(string $code, string $name, string $type, bool $active = true, int $businessId = 1): PaymentMethod
{
    return BusinessContext::run($businessId, fn () => PaymentMethod::create([
        'code' => $code, 'name' => $name, 'type' => $type, 'is_active' => $active, 'sort_order' => 50,
    ]));
}

/** A past sale (raw insert, as if recorded before a method changed). */
function pmSale(int $shop, int $sellerId, string $method, float $amount, string $day): void
{
    BusinessContext::run(1, fn () => DB::table('sales')->insert([
        'location_id' => $shop, 'sold_by' => $sellerId, 'payment_method' => $method, 'total_amount' => $amount,
        'discount_amount' => 0, 'is_reverted' => false, 'sale_date' => $day, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

function pmNewBusiness(): array
{
    $u = uniqid();
    $business = app(CreateBusiness::class)->handle([
        'name' => "PM Biz {$u}", 'industry' => 'retail', 'contact_phone' => '0754 000 222', 'owner_name' => 'Owner',
        'plan_id' => Plan::where('code', 'professional')->value('id'), 'start' => 'trial',
        'admin' => ['name' => 'PM Admin', 'email' => "pm-admin-{$u}@example.com", 'password' => 'secret-pass-1'],
        'business_type' => 'retail', 'store_name' => 'Main Store', 'shops' => ['Shop A'],
    ], null);

    return [$business, User::withoutGlobalScopes()->where('business_id', $business->id)->sole()];
}

function pmReport($test, int $shop, string $day)
{
    return $test->getJson("/api/v1/reports/sales?from={$day}&to={$day}&location_id={$shop}")->assertOk();
}

beforeEach(function () {
    pmPin();
    $this->admin = User::factory()->admin()->create(['business_id' => 1]);
    $this->shop = pmShop();
    $this->seller = User::factory()->seller()->create(['business_id' => 1, 'location_id' => $this->shop]);
    $this->keeper = User::factory()->storeKeeper()->create(['business_id' => 1, 'location_id' => null]);
    $this->day = today()->subDay()->toDateString();
});

// ── GET /payment-methods ──────────────────────────────────────────────────────

it('lists the active methods in sort order for any business user', function () {
    pmSetMethod('tigo', ['is_active' => false]);

    foreach ([$this->admin, $this->keeper, $this->seller] as $user) {
        pmAs($user);
        $data = $this->getJson('/api/v1/payment-methods')->assertOk()->json('data');
        expect(array_column($data, 'code'))->toBe(['nmb', 'airtel', 'vodacom', 'cash']);
        expect(array_keys($data[0]))->toBe(['id', 'code', 'name', 'type', 'is_active', 'sort_order']);
        expect($data[0])->toMatchArray(['code' => 'nmb', 'name' => 'NMB', 'type' => 'bank', 'is_active' => true, 'sort_order' => 1]);
    }
});

it('lists switched-off methods with ?all=1 for settings.manage holders only', function () {
    pmSetMethod('tigo', ['is_active' => false]);

    pmAs($this->admin);
    $all = $this->getJson('/api/v1/payment-methods?all=1')->assertOk()->json('data');
    expect(array_column($all, 'code'))->toBe(['nmb', 'airtel', 'vodacom', 'tigo', 'cash']);
    expect(collect($all)->firstWhere('code', 'tigo')['is_active'])->toBeFalse();

    foreach ([$this->keeper, $this->seller] as $user) {
        pmAs($user);
        $this->getJson('/api/v1/payment-methods?all=1')->assertForbidden()
            ->assertJsonPath('code', 'permission_denied')->assertJsonPath('permission', 'settings.manage');
    }
});

it("never shows or changes another business's methods", function () {
    [$other] = pmNewBusiness();
    $foreign = pmAddMethod('pm_foreign', 'PM Foreign', 'cash', true, $other->id);

    pmAs($this->admin);
    expect(array_column($this->getJson('/api/v1/payment-methods?all=1')->json('data'), 'code'))->not->toContain('pm_foreign');
    $this->putJson("/api/v1/payment-methods/{$foreign->id}", ['name' => 'Hijack'])->assertNotFound();
});

// ── POST / PUT /payment-methods ───────────────────────────────────────────────

it('creates a method with a code generated from the name, de-duplicated within the business', function () {
    pmAs($this->admin);
    $max = (int) BusinessContext::run(1, fn () => PaymentMethod::max('sort_order'));

    $this->postJson('/api/v1/payment-methods', ['name' => '  M-Pesa  ', 'type' => 'mobile_money'])
        ->assertCreated()
        ->assertJsonPath('data.code', 'm_pesa')
        ->assertJsonPath('data.name', 'M-Pesa')
        ->assertJsonPath('data.type', 'mobile_money')
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.sort_order', $max + 1);

    $this->postJson('/api/v1/payment-methods', ['name' => 'M Pesa', 'type' => 'mobile_money'])
        ->assertCreated()->assertJsonPath('data.code', 'm_pesa_2');
    $this->postJson('/api/v1/payment-methods', ['name' => 'M_Pesa', 'type' => 'mobile_money', 'is_active' => false, 'sort_order' => 9])
        ->assertCreated()->assertJsonPath('data.code', 'm_pesa_3')
        ->assertJsonPath('data.is_active', false)->assertJsonPath('data.sort_order', 9);

    // Reserved deposit channels and existing codes are never reused
    $this->postJson('/api/v1/payment-methods', ['name' => 'Saloon', 'type' => 'cash'])->assertCreated()->assertJsonPath('data.code', 'saloon_2');
    $this->postJson('/api/v1/payment-methods', ['name' => 'Cash!!', 'type' => 'cash'])->assertCreated()->assertJsonPath('data.code', 'cash_2');
    $this->postJson('/api/v1/payment-methods', ['name' => '***', 'type' => 'cash'])->assertCreated()->assertJsonPath('data.code', 'method');

    // At most 30 characters, suffix included
    $long = str_repeat('Benki ya Taifa ', 3);
    $first = $this->postJson('/api/v1/payment-methods', ['name' => trim($long), 'type' => 'bank'])->assertCreated()->json('data.code');
    $second = $this->postJson('/api/v1/payment-methods', ['name' => trim($long).' 2', 'type' => 'bank'])->assertCreated()->json('data.code');
    expect(strlen($first))->toBeLessThanOrEqual(30)->and(strlen($second))->toBeLessThanOrEqual(30)
        ->and($first)->toBe('benki_ya_taifa_benki_ya_taifa')
        ->and($second)->toBe('benki_ya_taifa_benki_ya_taif_2');
});

it('validates name (required, max 60, unique ignoring case), type and code on create', function () {
    pmAs($this->admin);

    $this->postJson('/api/v1/payment-methods', ['type' => 'cash'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/payment-methods', ['name' => str_repeat('x', 61), 'type' => 'cash'])->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/payment-methods', ['name' => 'nmb', 'type' => 'bank'])->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/payment-methods', ['name' => 'PM Card', 'type' => 'card'])->assertJsonValidationErrors('type');
    $this->postJson('/api/v1/payment-methods', ['name' => 'PM Card', 'type' => 'bank', 'code' => 'card'])->assertJsonValidationErrors('code');
});

it('edits name, type, order and on/off but never the code', function () {
    pmAs($this->admin);
    $m = pmAddMethod('pm_tigo2', 'PM Tigo Two', 'mobile_money'); // brand new, never used

    $this->putJson("/api/v1/payment-methods/{$m->id}", [
        'name' => 'Mixx by Yas', 'type' => 'bank', 'sort_order' => 7, 'is_active' => '0', 'code' => 'pm_tigo2',
    ])->assertOk()->assertJson(['data' => [
        'id' => $m->id, 'code' => 'pm_tigo2', 'name' => 'Mixx by Yas', 'type' => 'bank', 'is_active' => false, 'sort_order' => 7,
    ]]);

    $this->putJson("/api/v1/payment-methods/{$m->id}", ['code' => 'mixx'])->assertJsonValidationErrors('code');
    $this->putJson("/api/v1/payment-methods/{$m->id}", ['name' => 'AIRTEL'])->assertJsonValidationErrors('name');
    $this->putJson("/api/v1/payment-methods/{$m->id}", ['name' => 'MIXX BY YAS'])->assertOk(); // its own name, new case
    $this->putJson("/api/v1/payment-methods/{$m->id}", ['type' => 'crypto'])->assertJsonValidationErrors('type');
    expect(pmMethod('pm_tigo2')->code)->toBe('pm_tigo2');
});

it("refuses a type change once the method has a sale or a deposit; other fields stay editable", function () {
    pmAs($this->admin);
    $sold = pmAddMethod('pm_sold', 'PM Sold', 'mobile_money');
    $deposited = pmAddMethod('pm_dep', 'PM Dep', 'bank');
    $fresh = pmAddMethod('pm_fresh', 'PM Fresh', 'mobile_money');
    pmSale($this->shop, $this->seller->id, 'pm_sold', 100, $this->day);
    BusinessContext::run(1, fn () => DB::table('bank_deposits')->insert([
        'location_id' => $this->shop, 'deposit_date' => $this->day, 'channel' => 'pm_dep', 'amount' => 10,
        'verified_by' => $this->admin->id, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]));

    $this->putJson("/api/v1/payment-methods/{$sold->id}", ['type' => 'bank'])
        ->assertStatus(422)->assertJsonPath('code', 'payment_method_in_use');
    $this->putJson("/api/v1/payment-methods/{$deposited->id}", ['type' => 'mobile_money', 'name' => 'PM Dep 2'])
        ->assertStatus(422)->assertJsonPath('code', 'payment_method_in_use');
    expect(pmMethod('pm_sold')->type)->toBe('mobile_money')->and(pmMethod('pm_dep')->name)->toBe('PM Dep');

    // Same type re-sent, and name / order / on-off, are fine on a used method
    $this->putJson("/api/v1/payment-methods/{$sold->id}", ['type' => 'mobile_money', 'name' => 'PM Sold 2', 'sort_order' => 3, 'is_active' => false])
        ->assertOk()->assertJsonPath('data.name', 'PM Sold 2')->assertJsonPath('data.is_active', false);
    // A brand-new unused method may change type
    $this->putJson("/api/v1/payment-methods/{$fresh->id}", ['type' => 'bank'])->assertOk()->assertJsonPath('data.type', 'bank');
});

it("refuses to switch off the business's last active method", function () {
    [$business, $admin] = pmNewBusiness();
    pmAs($admin);
    $ids = BusinessContext::run($business->id, fn () => PaymentMethod::ordered()->pluck('id', 'code'));

    foreach (['nmb', 'airtel', 'vodacom', 'tigo'] as $code) {
        $this->putJson("/api/v1/payment-methods/{$ids[$code]}", ['is_active' => false])->assertOk();
    }
    $this->putJson("/api/v1/payment-methods/{$ids['cash']}", ['is_active' => false])
        ->assertStatus(422)->assertJsonPath('code', 'last_payment_method');
    // Other edits of the last one, and switching one back on, still work
    $this->putJson("/api/v1/payment-methods/{$ids['cash']}", ['name' => 'Taslimu', 'is_active' => true])->assertOk();
    $this->putJson("/api/v1/payment-methods/{$ids['tigo']}", ['is_active' => true])->assertOk();
    $this->putJson("/api/v1/payment-methods/{$ids['cash']}", ['is_active' => false])->assertOk();
});

it('needs settings.manage to create or edit a method', function () {
    $cash = pmMethod('cash');
    foreach ([$this->keeper, $this->seller] as $user) {
        pmAs($user);
        $this->postJson('/api/v1/payment-methods', ['name' => 'PM Nope', 'type' => 'cash'])
            ->assertForbidden()->assertJsonPath('permission', 'settings.manage');
        $this->putJson("/api/v1/payment-methods/{$cash->id}", ['name' => 'PM Nope'])
            ->assertForbidden()->assertJsonPath('permission', 'settings.manage');
    }
    expect(pmMethod('cash')->name)->toBe('Cash');
});

// ── Validation everywhere a method code is taken ───────────────────────────────

it('takes only an active method code of the business on a sale', function () {
    [$other] = pmNewBusiness();
    pmAddMethod('pm_foreign', 'PM Foreign', 'cash', true, $other->id);
    pmAddMethod('pm_new', 'PM New', 'mobile_money');
    pmSetMethod('tigo', ['is_active' => false]);
    pmAs($this->admin);

    foreach (['tigo', 'pm_foreign', 'nope', 'mobile', ''] as $code) {
        $this->postJson('/api/v1/sales', ['payment_method' => $code])->assertUnprocessable()->assertJsonValidationErrors('payment_method');
    }
    foreach (['pm_new', 'airtel'] as $code) {
        $this->postJson('/api/v1/sales', ['payment_method' => $code])->assertUnprocessable()->assertJsonMissingValidationErrors('payment_method');
    }
});

it('records a sale with a new method and shows its current name on the sale', function () {
    $category = DB::table('categories')->insertGetId(['name' => 'PM Cat '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
    $product = DB::table('products')->insertGetId([
        'category_id' => $category, 'name' => 'PM Prod '.uniqid(), 'wholesale_price' => 800, 'retail_price' => 1000,
        'wholesale_threshold' => 12, 'latest_cost' => 500, 'created_at' => now(), 'updated_at' => now(),
    ]);
    pmAddMethod('pm_mpesa', 'M-Pesa', 'mobile_money');
    pmAs($this->admin);

    $id = $this->postJson('/api/v1/sales', [
        'payment_method' => 'pm_mpesa', 'sale_date' => today()->toDateString(), 'location_id' => $this->shop,
        'items' => [['product_id' => $product, 'quantity' => 1]],
    ])->assertCreated()->assertJsonPath('data.payment_method', 'pm_mpesa')->assertJsonPath('data.payment_method_name', 'M-Pesa')->json('data.id');

    pmSetMethod('pm_mpesa', ['name' => 'Vodacom M-Pesa', 'is_active' => false]);
    $this->getJson("/api/v1/sales/{$id}")->assertOk()->assertJsonPath('data.payment_method_name', 'Vodacom M-Pesa');
    $row = collect($this->getJson("/api/v1/sales?location_id={$this->shop}")->json('data'))->firstWhere('id', $id);
    expect($row['payment_method_name'])->toBe('Vodacom M-Pesa');
});

it("takes saloon, mobile, or a bank or cash method code as a deposit channel; never a network's code", function () {
    [$other] = pmNewBusiness();
    pmAddMethod('pm_foreign', 'PM Foreign', 'cash', true, $other->id);
    pmAddMethod('pm_crdb', 'CRDB', 'bank');
    pmAddMethod('pm_old_bank', 'PM Old Bank', 'bank', false);
    pmSale($this->shop, $this->seller->id, 'tigo', 3000, $this->day);
    pmSale($this->shop, $this->seller->id, 'airtel', 2000, $this->day);
    pmSale($this->shop, $this->seller->id, 'pm_crdb', 4000, $this->day);
    pmSale($this->shop, $this->seller->id, 'nmb', 6000, $this->day);
    pmSetMethod('tigo', ['is_active' => false]);
    pmAs($this->admin);

    $post = fn (string $channel) => $this->postJson('/api/v1/bank-deposits', ['location_id' => $this->shop, 'deposit_date' => $this->day, 'channel' => $channel]);
    foreach (['airtel', 'vodacom', 'tigo', 'pm_foreign', 'nope'] as $channel) {
        $post($channel)->assertUnprocessable()->assertJsonValidationErrors('channel');
    }
    // A switched-off bank is a valid channel; with no sales that day there is nothing to verify.
    $post('pm_old_bank')->assertUnprocessable()->assertJsonMissingValidationErrors('channel')
        ->assertJsonPath('message', 'There are no sales to verify for this payment method on this day.');

    // mobile = every mobile_money method together, a switched-off network's past sales included
    $post('mobile')->assertCreated()->assertJsonPath('data.amount', '5000.00');
    // a second bank deposits on its own, next to nmb
    $post('pm_crdb')->assertCreated()->assertJsonPath('data.amount', '4000.00');
    $post('nmb')->assertCreated()->assertJsonPath('data.amount', '6000.00');

    $report = pmReport($this, $this->shop, $this->day)
        ->assertJsonPath('data.0.deposits.mobile.amount', '5000.00')
        ->assertJsonPath('data.0.deposits.pm_crdb.amount', '4000.00')
        ->assertJsonPath('data.0.deposits.nmb.amount', '6000.00')
        ->assertJsonPath('data.0.deposits.cash', null);
    expect($report->json('meta.deposit_channels'))->toBe([
        ['channel' => 'nmb', 'name' => 'NMB'],
        ['channel' => 'cash', 'name' => 'Cash'],
        ['channel' => 'pm_crdb', 'name' => 'CRDB'],
        ['channel' => 'mobile', 'name' => 'Mobile money'],
        ['channel' => 'saloon', 'name' => 'Saloon'],
    ]);
    expect(array_keys($report->json('data.0.deposits')))->toBe(['nmb', 'cash', 'pm_crdb', 'mobile', 'saloon']);
});

it("verifies a switched-off bank method's past sales by its code", function () {
    pmAddMethod('pm_off_bank', 'PM Off Bank', 'bank');
    pmSale($this->shop, $this->seller->id, 'pm_off_bank', 4500, $this->day);
    pmSetMethod('pm_off_bank', ['is_active' => false]);
    pmAs($this->admin);

    $this->postJson('/api/v1/bank-deposits', ['location_id' => $this->shop, 'deposit_date' => $this->day, 'channel' => 'pm_off_bank'])
        ->assertCreated()->assertJsonPath('data.amount', '4500.00');
    pmReport($this, $this->shop, $this->day)->assertJsonPath('data.0.deposits.pm_off_bank.amount', '4500.00');
});

it('keeps the pre-Project 4 report keys: cash and nmb by code, mobile as the mobile money total', function () {
    pmAddMethod('pm_halo', 'HaloPesa', 'mobile_money');
    pmAddMethod('pm_crdb', 'CRDB', 'bank');
    pmSale($this->shop, $this->seller->id, 'cash', 1000, $this->day);
    pmSale($this->shop, $this->seller->id, 'nmb', 2000, $this->day);
    pmSale($this->shop, $this->seller->id, 'pm_crdb', 4000, $this->day);
    pmSale($this->shop, $this->seller->id, 'airtel', 300, $this->day);
    pmSale($this->shop, $this->seller->id, 'pm_halo', 700, $this->day);
    pmAs($this->admin);

    pmReport($this, $this->shop, $this->day)
        ->assertJsonPath('data.0.cash', '1000.00')
        ->assertJsonPath('data.0.nmb', '2000.00')
        ->assertJsonPath('data.0.mobile', '1000.00')
        ->assertJsonPath('data.0.total', '8000.00');

    // deposits.nmb and deposits.cash are always there for the old UI, even with nmb off and unused
    pmSetMethod('nmb', ['is_active' => false]);
    $quiet = today()->subDays(4)->toDateString();
    pmSale($this->shop, $this->seller->id, 'pm_crdb', 50, $quiet);
    $r = pmReport($this, $this->shop, $quiet)
        ->assertJsonPath('data.0.deposits.nmb', null)
        ->assertJsonPath('data.0.deposits.cash', null)
        ->assertJsonPath('data.0.nmb', '0.00');
    expect(array_keys($r->json('data.0.deposits')))->toContain('nmb', 'cash', 'mobile', 'saloon');
    expect(array_column($r->json('meta.payment_methods'), 'code'))->not->toContain('nmb');
});

// ── Sales Report (GET /reports/sales) ───────────────────────────────────────────

it('shows a renamed method with its new name on old sales', function () {
    pmSale($this->shop, $this->seller->id, 'vodacom', 4000, $this->day);
    pmSetMethod('vodacom', ['name' => 'Vodacom M-Pesa']);
    pmAs($this->admin);

    $report = pmReport($this, $this->shop, $this->day);
    expect(collect($report->json('meta.payment_methods'))->firstWhere('code', 'vodacom'))->toBe([
        'code' => 'vodacom', 'name' => 'Vodacom M-Pesa', 'type' => 'mobile_money', 'is_active' => true, 'sort_order' => 3,
    ]);
    $report->assertJsonPath('data.0.methods.vodacom', '4000.00');

    // A renamed bank method's deposit channel carries the new name too
    pmSetMethod('nmb', ['name' => 'NMB Bank']);
    expect(collect(pmReport($this, $this->shop, $this->day)->json('meta.deposit_channels'))->firstWhere('channel', 'nmb')['name'])->toBe('NMB Bank');
});

it('still shows and totals a switched-off method on past sales (Review Focus 5)', function () {
    pmSale($this->shop, $this->seller->id, 'tigo', 3000, $this->day);
    pmSale($this->shop, $this->seller->id, 'tigo', 2000, $this->day);
    pmSale($this->shop, $this->seller->id, 'cash', 1000, $this->day);
    pmSetMethod('tigo', ['is_active' => false, 'name' => 'Tigo (old)']);
    pmAs($this->admin);

    $report = pmReport($this, $this->shop, $this->day)
        ->assertJsonPath('data.0.methods.tigo', '5000.00')
        ->assertJsonPath('data.0.by_type.mobile_money', '5000.00')
        ->assertJsonPath('data.0.total', '6000.00')
        ->assertJsonPath('meta.totals.methods.tigo', '5000.00')
        ->assertJsonPath('meta.totals.total', '6000.00')
        ->assertJsonPath('data.0.mobile', '5000.00');
    expect(collect($report->json('meta.payment_methods'))->firstWhere('code', 'tigo'))
        ->toMatchArray(['name' => 'Tigo (old)', 'is_active' => false]);

    // A switched-off method with no sales in the range is not a column
    $empty = today()->subDays(3)->toDateString();
    pmSale($this->shop, $this->seller->id, 'cash', 10, $empty);
    expect(array_column(pmReport($this, $this->shop, $empty)->json('meta.payment_methods'), 'code'))->not->toContain('tigo');
});

it('totals sales by method type per row and for the range', function () {
    $day2 = today()->subDays(2)->toDateString();
    pmAddMethod('pm_crdb', 'CRDB', 'bank');
    pmAddMethod('pm_halo', 'HaloPesa', 'mobile_money');
    pmSale($this->shop, $this->seller->id, 'nmb', 7000, $this->day);
    pmSale($this->shop, $this->seller->id, 'pm_crdb', 3000, $this->day);
    pmSale($this->shop, $this->seller->id, 'airtel', 1500, $this->day);
    pmSale($this->shop, $this->seller->id, 'pm_halo', 500, $this->day);
    pmSale($this->shop, $this->seller->id, 'cash', 2000, $this->day);
    pmSale($this->shop, $this->seller->id, 'cash', 1000, $day2);
    pmSale($this->shop, $this->seller->id, 'pm_gone', 250, $day2); // a code with no method row
    pmAs($this->admin);

    $report = $this->getJson("/api/v1/reports/sales?from={$day2}&to={$this->day}&location_id={$this->shop}")->assertOk();
    $report->assertJsonPath('data.0.sale_date', $this->day)
        ->assertJsonPath('data.0.by_type', ['mobile_money' => '2000.00', 'bank' => '10000.00', 'cash' => '2000.00', 'other' => '0.00'])
        ->assertJsonPath('data.0.total', '14000.00')
        ->assertJsonPath('data.1.by_type', ['mobile_money' => '0.00', 'bank' => '0.00', 'cash' => '1000.00', 'other' => '250.00'])
        ->assertJsonPath('data.1.methods.pm_gone', '250.00')
        ->assertJsonPath('meta.totals.by_type', ['mobile_money' => '2000.00', 'bank' => '10000.00', 'cash' => '3000.00', 'other' => '250.00'])
        ->assertJsonPath('meta.totals.sales_count', 7)
        ->assertJsonPath('meta.totals.total', '15250.00');
    expect(collect($report->json('meta.payment_methods'))->last())
        ->toBe(['code' => 'pm_gone', 'name' => 'pm_gone', 'type' => null, 'is_active' => false, 'sort_order' => null]);
});
