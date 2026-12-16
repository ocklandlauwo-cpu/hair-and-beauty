<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

function prHeaders(): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.User::factory()->superAdmin()->create()->createToken('test')->plainTextToken];
}

function prBusiness(?string $trialEndsAt = null): Business
{
    $name = 'Rev Biz '.uniqid();

    return Business::create([
        'name' => $name,
        'slug' => Str::slug($name),
        'industry' => 'retail',
        'contact_phone' => '0754 000 333',
        'owner_name' => 'Owner',
        'plan_id' => Plan::where('code', 'business')->value('id'),
        'trial_ends_at' => $trialEndsAt,
        'is_active' => true,
    ]);
}

function prEntry(Business $b, array $attrs): SubscriptionEntry
{
    return SubscriptionEntry::create($attrs + [
        'business_id' => $b->id,
        'type' => 'subscription',
        'plan_id' => $b->plan_id,
        'billing_cycle' => 'monthly',
        'period_start' => '2026-01-01',
        'period_end' => '2026-01-31',
        'payment_method' => 'cash',
    ]);
}

it('lists plans with prices, limits and features', function () {
    $plans = collect($this->getJson('/api/v1/platform/plans', prHeaders())->assertOk()->json('data'));

    expect($plans->pluck('code')->all())->toContain('starter', 'business', 'professional');
    $business = $plans->firstWhere('code', 'business');
    expect(array_keys($business))->toEqualCanonicalizing(['id', 'code', 'business_type', 'max_vehicles', 'name', 'monthly_price', 'annual_price',
        'max_shops', 'max_users', 'max_products', 'sms_per_month', 'features', 'is_active'])
        ->and($business['features'])->toContain('bank_cash');
});

it('updates a plan and the code cannot change', function () {
    $plan = Plan::where('code', 'starter')->firstOrFail();
    $headers = prHeaders();
    $body = ['name' => 'Starter Plus', 'monthly_price' => 30000, 'annual_price' => 300000, 'max_shops' => 2,
        'max_users' => 4, 'max_products' => null, 'sms_per_month' => 10, 'features' => ['bank_cash'], 'is_active' => false];

    $this->putJson("/api/v1/platform/plans/{$plan->id}", $body + ['code' => 'starter_plus'], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['code']);
    expect($plan->fresh()->name)->toBe('Starter');

    $res = $this->putJson("/api/v1/platform/plans/{$plan->id}", $body + ['code' => 'starter'], $headers)->assertOk();
    expect($res->json('data.code'))->toBe('starter')
        ->and($res->json('data.name'))->toBe('Starter Plus');

    $fresh = $plan->fresh();
    expect($fresh->code)->toBe('starter')
        ->and($fresh->name)->toBe('Starter Plus')
        ->and((float) $fresh->monthly_price)->toBe(30000.0)
        ->and((float) $fresh->annual_price)->toBe(300000.0)
        ->and($fresh->max_shops)->toBe(2)
        ->and($fresh->max_users)->toBe(4)
        ->and($fresh->max_products)->toBeNull()
        ->and($fresh->sms_per_month)->toBe(10)
        ->and($fresh->features)->toBe(['bank_cash'])
        ->and($fresh->is_active)->toBeFalse();

    // Features can be emptied; prices can't be negative.
    $this->putJson("/api/v1/platform/plans/{$plan->id}", ['features' => []] + $body, $headers)->assertOk();
    expect($plan->fresh()->features)->toBe([]);
    $this->putJson("/api/v1/platform/plans/{$plan->id}", ['monthly_price' => -1] + $body, $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['monthly_price']);
    $this->putJson("/api/v1/platform/plans/{$plan->id}", ['features' => ['bank_cash', 'teleport']] + $body, $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['features.1']);
    expect($plan->fresh()->features)->toBe([]);
});

it('revenue totals, by_month and payments exclude voided and zero-amount entries', function () {
    $headers = prHeaders();
    $before = $this->getJson('/api/v1/platform/revenue', $headers)->assertOk()->json('data');

    $today = now('Africa/Dar_es_Salaam')->startOfDay();
    $lastMonth = $today->copy()->startOfMonth()->subMonthNoOverflow();
    $b = prBusiness($today->copy()->addDays(20)->toDateString());

    prEntry($b, ['amount' => 1000, 'paid_at' => $today->toDateString(), 'payment_reference' => 'R1']);
    prEntry($b, ['type' => 'addon', 'plan_id' => null, 'billing_cycle' => null, 'addon_type' => 'sms', 'addon_quantity' => 100,
        'amount' => 300, 'paid_at' => $today->toDateString()]);
    prEntry($b, ['amount' => 2000, 'paid_at' => $lastMonth->toDateString()]);
    prEntry($b, ['amount' => 5000, 'paid_at' => $today->toDateString(), 'voided_at' => now(), 'void_reason' => 'mistake']);
    prEntry($b, ['type' => 'extension', 'plan_id' => null, 'billing_cycle' => null, 'payment_method' => null,
        'amount' => 0, 'note' => 'goodwill']);
    prEntry($b, ['amount' => 0, 'payment_method' => null]);

    $after = $this->getJson('/api/v1/platform/revenue', $headers)->assertOk()->json('data');

    $delta = fn (string $k) => round($after['totals'][$k] - $before['totals'][$k], 2);
    expect($delta('this_month'))->toBe(1300.0)
        ->and($delta('last_month'))->toBe(2000.0)
        ->and($delta('this_year'))->toBe($lastMonth->year === $today->year ? 3300.0 : 1300.0);

    expect($after['by_month'])->toHaveCount(12)
        ->and($after['by_month'][11]['month'])->toBe($today->format('Y-m'))
        ->and($after['by_month'][10]['month'])->toBe($lastMonth->format('Y-m'))
        ->and($after['by_month'][0]['month'])->toBe($today->copy()->startOfMonth()->subMonthsNoOverflow(11)->format('Y-m'))
        ->and(round($after['by_month'][11]['amount'] - $before['by_month'][11]['amount'], 2))->toBe(1300.0)
        ->and(round($after['by_month'][10]['amount'] - $before['by_month'][10]['amount'], 2))->toBe(2000.0);
    foreach ($after['by_month'] as $row) {
        expect(array_keys($row))->toBe(['month', 'amount']);
    }

    $payments = collect($this->getJson("/api/v1/platform/revenue?business_id={$b->id}", $headers)->assertOk()->json('data.payments'));
    expect($payments->pluck('amount')->map(fn ($a) => (float) $a)->sort()->values()->all())->toBe([300.0, 1000.0, 2000.0])
        ->and(array_keys($payments->first()))->toEqualCanonicalizing(['id', 'business', 'type', 'amount', 'payment_method', 'payment_reference', 'paid_at'])
        ->and($payments->first()['business'])->toBe(['id' => $b->id, 'name' => $b->name])
        ->and($payments->pluck('paid_at')->all())->toBe(collect($payments->pluck('paid_at'))->sortDesc()->values()->all());

    $d = $today->toDateString();
    $todayOnly = collect($this->getJson("/api/v1/platform/revenue?business_id={$b->id}&from={$d}&to={$d}", $headers)->assertOk()->json('data.payments'));
    expect($todayOnly->pluck('amount')->map(fn ($a) => (float) $a)->sort()->values()->all())->toBe([300.0, 1000.0]);

    $this->getJson('/api/v1/platform/revenue?from=2026-12-01&to=2026-11-01', $headers)->assertUnprocessable();
});

it('revenue lists businesses expiring in the next 30 days that are active, on trial or in grace', function () {
    $today = now('Africa/Dar_es_Salaam')->startOfDay();
    $active = prBusiness();
    prEntry($active, ['amount' => 100, 'paid_at' => $today->toDateString(),
        'period_start' => $today->copy()->subDays(20)->toDateString(), 'period_end' => $today->copy()->addDays(10)->toDateString()]);
    $farActive = prBusiness();
    prEntry($farActive, ['amount' => 100, 'paid_at' => $today->toDateString(),
        'period_start' => $today->toDateString(), 'period_end' => $today->copy()->addDays(60)->toDateString()]);
    $grace = prBusiness($today->copy()->subDays(3)->toDateString());
    $readOnly = prBusiness($today->copy()->subDays(8)->toDateString());
    $trial = prBusiness($today->copy()->addDays(5)->toDateString());
    $farTrial = prBusiness($today->copy()->addDays(45)->toDateString());

    $expiring = collect($this->getJson('/api/v1/platform/revenue', prHeaders())->assertOk()->json('data.expiring'));

    expect($expiring->pluck('id'))->toContain($active->id, $grace->id, $trial->id)
        ->not->toContain($farActive->id, $readOnly->id, $farTrial->id, 1);
    expect($expiring->firstWhere('id', $active->id))->toBe(['id' => $active->id, 'name' => $active->name,
        'ends_at' => $today->copy()->addDays(10)->toDateString(), 'days_left' => 10])
        ->and($expiring->firstWhere('id', $grace->id)['days_left'])->toBe(-3)
        ->and($expiring->firstWhere('id', $trial->id)['days_left'])->toBe(5)
        ->and($expiring->pluck('ends_at')->all())->toBe($expiring->pluck('ends_at')->sort()->values()->all());
});

it('pages the revenue payment list and validates its business filter', function () {
    $headers = prHeaders();

    $res = $this->getJson('/api/v1/platform/revenue', $headers)->assertOk();
    expect($res->json('data.payments_meta.per_page'))->toBe(100)
        ->and($res->json('data.payments_meta.current_page'))->toBe(1)
        ->and(count($res->json('data.payments')))->toBeLessThanOrEqual(100);

    $this->getJson('/api/v1/platform/revenue?business_id=999999999', $headers)->assertUnprocessable()->assertJsonValidationErrors('business_id');
    $this->getJson('/api/v1/platform/revenue?page=0', $headers)->assertUnprocessable()->assertJsonValidationErrors('page');
});
