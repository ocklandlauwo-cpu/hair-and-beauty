<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use App\Services\Sms\SalesSummary;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/*
 * SMS Task 5: the summary period (latest ended period, due from 07:00 Africa/Dar_es_Salaam) and
 * the summary text.
 */

function ssBusiness(string $name = 'Mama Shop'): Business
{
    return Business::create([
        'name' => $name, 'slug' => 'ss-'.uniqid(), 'industry' => 'retail', 'owner_name' => 'O',
        'is_active' => true, 'plan_id' => Plan::where('code', 'business')->value('id'),
        'trial_ends_at' => '2027-06-30',
    ])->refresh();
}

function ssLocation(Business $b, string $name, string $type = 'shop', bool $active = true): int
{
    return BusinessContext::run($b, fn () => DB::table('locations')->insertGetId([
        'name' => $name, 'type' => $type, 'is_active' => $active, 'created_at' => now(), 'updated_at' => now(),
    ]));
}

/** One sale of $qty items at $price (cost $cost each) with the given discount. */
function ssSale(Business $b, int $shop, string $date, int $qty, int $price, int $cost, int $discount = 0, bool $reverted = false): void
{
    BusinessContext::run($b, function () use ($b, $shop, $date, $qty, $price, $cost, $discount, $reverted) {
        $user = User::withoutGlobalScopes()->where('business_id', $b->id)->value('id')
            ?? User::factory()->admin()->create(['business_id' => $b->id])->id;
        $category = DB::table('categories')->insertGetId(['name' => 'SS Cat '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        $product = DB::table('products')->insertGetId([
            'category_id' => $category, 'name' => 'SS Product '.uniqid(), 'wholesale_price' => $cost, 'retail_price' => $price,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $sale = DB::table('sales')->insertGetId([
            'location_id' => $shop, 'sold_by' => $user, 'payment_method' => 'nmb', 'total_amount' => $qty * $price - $discount,
            'discount_amount' => $discount, 'is_reverted' => $reverted, 'sale_date' => $date, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('sale_items')->insert([
            'sale_id' => $sale, 'product_id' => $product, 'quantity' => $qty, 'unit_price' => $price, 'unit_cost' => $cost,
            'price_tier' => 'retail', 'created_at' => now(),
        ]);
    });
}

function ssAt(string $local): Carbon
{
    return Carbon::parse($local, 'Africa/Dar_es_Salaam');
}

afterEach(fn () => Carbon::setTestNow());

// ── periodFor ────────────────────────────────────────────────────────────────

it('finds the latest ended period, due from 07:00', function (string $frequency, string $now, ?string $key, ?string $label, ?string $from, ?string $to) {
    $p = SalesSummary::periodFor($frequency, ssAt($now));

    if ($key === null) {
        expect($p)->toBeNull();

        return;
    }

    expect($p['key'])->toBe($key)
        ->and($p['label'])->toBe($label)
        ->and($p['from']->toDateString())->toBe($from)
        ->and($p['to']->toDateString())->toBe($to);
})->with([
    // 8 Dec 2026 is a Tuesday; weeks run Monday-Sunday.
    'daily at 07:00' => ['daily', '2026-12-09 07:00', 'daily:2026-12-08', 'Tue 8 Dec', '2026-12-08', '2026-12-08'],
    'daily at 06:59' => ['daily', '2026-12-09 06:59', 'daily:2026-12-07', 'Mon 7 Dec', '2026-12-07', '2026-12-07'],
    'daily late evening' => ['daily', '2026-12-09 23:59', 'daily:2026-12-08', 'Tue 8 Dec', '2026-12-08', '2026-12-08'],
    'daily, brief example (8 Dec 2025 is a Monday)' => ['daily', '2025-12-09 07:00', 'daily:2025-12-08', 'Mon 8 Dec', '2025-12-08', '2025-12-08'],
    'weekly Monday 07:00' => ['weekly', '2026-12-07 07:00', 'weekly:2026-11-30', '30 Nov–6 Dec', '2026-11-30', '2026-12-06'],
    'weekly Monday 06:59' => ['weekly', '2026-12-07 06:59', 'weekly:2026-11-23', '23–29 Nov', '2026-11-23', '2026-11-29'],
    'weekly, brief example (Mon 8 Dec 2025)' => ['weekly', '2025-12-08 07:00', 'weekly:2025-12-01', '1–7 Dec', '2025-12-01', '2025-12-07'],
    'weekly Wednesday' => ['weekly', '2026-12-09 12:00', 'weekly:2026-11-30', '30 Nov–6 Dec', '2026-11-30', '2026-12-06'],
    'weekly across years' => ['weekly', '2027-01-04 07:00', 'weekly:2026-12-28', '28 Dec–3 Jan', '2026-12-28', '2027-01-03'],
    'monthly 1st 07:00' => ['monthly', '2026-12-01 07:00', 'monthly:2026-11', 'Nov 2026', '2026-11-01', '2026-11-30'],
    'monthly 1st 06:59' => ['monthly', '2026-12-01 06:59', 'monthly:2026-10', 'Oct 2026', '2026-10-01', '2026-10-31'],
    'monthly mid-month' => ['monthly', '2026-12-15 12:00', 'monthly:2026-11', 'Nov 2026', '2026-11-01', '2026-11-30'],
    'off' => ['off', '2026-12-09 07:00', null, null, null, null],
]);

it('reads the time in Africa/Dar_es_Salaam whatever timezone it is given in', function () {
    // 04:00 UTC = 07:00 in Dar es Salaam.
    expect(SalesSummary::periodFor('daily', Carbon::parse('2026-12-09 04:00', 'UTC'))['key'])->toBe('daily:2026-12-08')
        ->and(SalesSummary::periodFor('daily', Carbon::parse('2026-12-09 03:59', 'UTC'))['key'])->toBe('daily:2026-12-07');
});

// ── text ─────────────────────────────────────────────────────────────────────

it('writes the summary with sales after discount, gross profit and the top shop', function () {
    $b = ssBusiness();
    $kariakoo = ssLocation($b, 'Kariakoo');
    $mbezi = ssLocation($b, 'Mbezi');
    ssLocation($b, 'Main Store', 'store');

    ssSale($b, $kariakoo, '2026-12-08', 10, 100000, 75000);               // 1,000,000 / profit 250,000
    ssSale($b, $mbezi, '2026-12-08', 2, 125000, 95000, discount: 10000);  // 240,000 / profit 60,000
    ssSale($b, $mbezi, '2026-12-08', 50, 100000, 1000, reverted: true);   // reverted: ignored
    ssSale($b, $mbezi, '2026-12-07', 50, 100000, 1000);                   // other day: ignored

    $text = SalesSummary::text($b, SalesSummary::periodFor('daily', ssAt('2026-12-09 07:00')));

    expect($text)->toBe('Mama Shop: Tue 8 Dec Sales TZS 1,240,000 (2 sales), profit TZS 310,000. Top shop: Kariakoo.');
});

it('sums the stored net total once (subtotal 10,000, discount 1,000 -> 9,000)', function () {
    $b = ssBusiness();
    $shop = ssLocation($b, 'Kariakoo');
    ssSale($b, $shop, '2026-12-08', 1, 10000, 4000, discount: 1000);

    $text = SalesSummary::text($b, SalesSummary::periodFor('daily', ssAt('2026-12-09 07:00')));

    expect($text)->toContain('Sales TZS 9,000 (1 sales)');
});

it('never names a non-shop location as the top shop', function () {
    $b = ssBusiness();
    $store = ssLocation($b, 'Main Store', 'store');
    $kariakoo = ssLocation($b, 'Kariakoo');
    ssLocation($b, 'Mbezi');
    ssSale($b, $store, '2026-12-08', 10, 100000, 1000);
    ssSale($b, $kariakoo, '2026-12-08', 1, 1000, 500);

    $text = SalesSummary::text($b, SalesSummary::periodFor('daily', ssAt('2026-12-09 07:00')));

    expect($text)->toEndWith('Top shop: Kariakoo.');
});

it('uses the display name and leaves out the top shop for a one-shop business', function () {
    $b = ssBusiness('Legal Name Ltd');
    $b->update(['settings' => ['display_name' => 'Mama Shop']]);
    $shop = ssLocation($b, 'Kariakoo');
    ssLocation($b, 'Closed Shop', 'shop', active: false);
    ssLocation($b, 'Main Store', 'store');
    ssSale($b, $shop, '2026-12-08', 10, 100000, 75000);

    $text = SalesSummary::text($b->refresh(), SalesSummary::periodFor('daily', ssAt('2026-12-09 07:00')));

    expect($text)->toBe('Mama Shop: Tue 8 Dec Sales TZS 1,000,000 (1 sales), profit TZS 250,000.');
});

it('sends zeros and no top shop for a period with no sales', function () {
    $b = ssBusiness();
    ssLocation($b, 'Kariakoo');
    ssLocation($b, 'Mbezi');

    $text = SalesSummary::text($b, SalesSummary::periodFor('weekly', ssAt('2026-12-08 07:00')));

    expect($text)->toBe('Mama Shop: 30 Nov–6 Dec Sales TZS 0 (0 sales), profit TZS 0.');
});

it('counts only its own business', function () {
    $b = ssBusiness();
    $other = ssBusiness('Other');
    ssLocation($b, 'Kariakoo');
    $otherShop = ssLocation($other, 'Elsewhere');
    ssSale($other, $otherShop, '2026-11-10', 1, 5000, 1000);

    $text = SalesSummary::text($b, SalesSummary::periodFor('monthly', ssAt('2026-12-01 07:00')));

    expect($text)->toBe('Mama Shop: Nov 2026 Sales TZS 0 (0 sales), profit TZS 0.');
});
