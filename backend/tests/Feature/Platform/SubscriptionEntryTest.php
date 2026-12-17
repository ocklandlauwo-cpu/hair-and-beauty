<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

/** Bearer headers for a fresh token of $user; guards are reset so each request authenticates on its own token. */
function seHeaders(User $user): array
{
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$user->createToken('test')->plainTextToken];
}

function seToday(): Carbon
{
    return now('Africa/Dar_es_Salaam')->startOfDay();
}

function sePlanId(string $code): int
{
    return Plan::where('code', $code)->value('id');
}

/** Creates a business through the wizard; returns [business, admin email]. */
function seWizard(?array $payment = null): array
{
    $u = uniqid();
    $email = "se-admin-{$u}@example.com";
    $payload = [
        'name' => "Sub Biz {$u}",
        'industry' => 'retail',
        'contact_phone' => '0754 000 222',
        'owner_name' => 'Owner',
        'plan_id' => sePlanId('business'),
        'start' => $payment ? 'payment' : 'trial',
        'admin' => ['name' => 'Admin', 'email' => $email, 'password' => 'secret-pass-1'],
        'business_type' => 'retail',
        'shops' => ['Shop A'],
    ];
    if ($payment) {
        $payload['payment'] = $payment;
    }
    $id = test()->postJson('/api/v1/platform/businesses', $payload, seHeaders(User::factory()->superAdmin()->create()))
        ->assertCreated()->json('data.id');

    return [Business::findOrFail($id), $email];
}

function seLogin(string $email): array
{
    Auth::forgetGuards();
    $token = test()->postJson('/api/v1/auth/login', ['login' => $email, 'password' => 'secret-pass-1'])
        ->assertOk()->json('data.token');
    Auth::forgetGuards();
    BusinessContext::set(null);

    return ['Authorization' => 'Bearer '.$token];
}

/** Monthly payment from today (wizard). */
function seActiveBusiness(): Business
{
    return seWizard(['billing_cycle' => 'monthly', 'amount' => 40000, 'payment_method' => 'cash',
        'paid_at' => seToday()->toDateString()])[0];
}

function sePost(Business $b, array $body, ?User $sa = null)
{
    return test()->postJson("/api/v1/platform/businesses/{$b->id}/entries", $body,
        seHeaders($sa ?? User::factory()->superAdmin()->create()));
}

it('a payment recorded for a read-only business unlocks its admin on the very next request', function () {
    [$b, $email] = seWizard();
    $admin = seLogin($email);
    $b->update(['trial_ends_at' => seToday()->subDays(8)->toDateString()]);

    $this->postJson('/api/v1/categories', ['name' => 'Before '.uniqid()], $admin)
        ->assertForbidden()->assertJsonPath('code', 'subscription_read_only');

    $sa = User::factory()->superAdmin()->create();
    $res = sePost($b, ['type' => 'subscription', 'plan_id' => sePlanId('business'), 'billing_cycle' => 'monthly',
        'amount' => 40000, 'payment_method' => 'mpesa', 'payment_reference' => 'MP1', 'paid_at' => seToday()->toDateString()], $sa)
        ->assertCreated();

    $start = seToday();
    $end = $start->copy()->addMonthNoOverflow()->subDay();
    expect($res->json('data.entry.type'))->toBe('subscription')
        ->and($res->json('data.entry.period_start'))->toBe($start->toDateString())
        ->and($res->json('data.entry.period_end'))->toBe($end->toDateString())
        ->and($res->json('data.entry.created_by'))->toBe($sa->id)
        ->and($res->json('data.access.status'))->toBe('active')
        ->and($res->json('data.access.ends_at'))->toBe($end->toDateString());

    Auth::forgetGuards();
    BusinessContext::set(null);
    $this->postJson('/api/v1/categories', ['name' => 'After '.uniqid()], $admin)->assertCreated();
});

it('renewal stacks: paying early starts the day after endsAt, and the plan follows the entry', function () {
    $b = seActiveBusiness();
    $endsAt = seToday()->addMonthNoOverflow()->subDay();

    $res = sePost($b, ['type' => 'subscription', 'plan_id' => sePlanId('professional'), 'billing_cycle' => 'annual',
        'amount' => 862500, 'payment_method' => 'bank', 'paid_at' => seToday()->toDateString()])->assertCreated();

    $start = $endsAt->copy()->addDay();
    $end = $start->copy()->addYearNoOverflow()->subDay();
    expect($res->json('data.entry.period_start'))->toBe($start->toDateString())
        ->and($res->json('data.entry.period_end'))->toBe($end->toDateString())
        ->and($res->json('data.entry.plan_id'))->toBe(sePlanId('professional'))
        ->and($res->json('data.access.ends_at'))->toBe($end->toDateString())
        ->and($b->fresh()->plan_id)->toBe(sePlanId('professional'));
});

it('subscription dates can be given explicitly and are validated', function () {
    $b = seActiveBusiness();
    $body = ['type' => 'subscription', 'plan_id' => sePlanId('business'), 'billing_cycle' => 'monthly',
        'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => '2026-11-27'];

    $res = sePost($b, $body + ['period_start' => '2027-03-01', 'period_end' => '2027-03-15'])->assertCreated();
    expect($res->json('data.entry.period_start'))->toBe('2027-03-01')
        ->and($res->json('data.entry.period_end'))->toBe('2027-03-15');

    sePost($b, $body + ['period_start' => '2027-03-10', 'period_end' => '2027-03-01'])
        ->assertUnprocessable()->assertJsonValidationErrors('period_end');
});

it('payment method and paid date are required when the amount is above zero', function () {
    $b = seActiveBusiness();
    $base = ['type' => 'subscription', 'plan_id' => sePlanId('business'), 'billing_cycle' => 'monthly'];

    sePost($b, $base + ['amount' => 40000])
        ->assertUnprocessable()->assertJsonValidationErrors(['payment_method', 'paid_at']);
    sePost($b, $base + ['amount' => 40000, 'payment_method' => 'visa', 'paid_at' => '2026-11-27'])
        ->assertUnprocessable()->assertJsonValidationErrors(['payment_method']);
    sePost($b, ['type' => 'subscription', 'amount' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['plan_id', 'billing_cycle']);
    sePost($b, ['type' => 'bogus'])->assertUnprocessable()->assertJsonValidationErrors(['type']);

    // Complimentary month: no payment details needed.
    $res = sePost($b, $base + ['amount' => 0])->assertCreated();
    expect($res->json('data.entry.payment_method'))->toBeNull()
        ->and($res->json('data.entry.paid_at'))->toBeNull();
});

it('an inactive plan cannot be chosen for a new subscription', function () {
    $b = seActiveBusiness();
    Plan::whereKey(sePlanId('starter'))->update(['is_active' => false]);

    sePost($b, ['type' => 'subscription', 'plan_id' => sePlanId('starter'), 'billing_cycle' => 'monthly', 'amount' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['plan_id']);
});

it('add days N with a reason extends endsAt by N; without a note it is rejected', function () {
    [$b] = seWizard(); // trial: ends today + 29
    $endsAt = seToday()->addDays(29);

    sePost($b, ['type' => 'extension', 'days' => 10])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    sePost($b, ['type' => 'extension', 'days' => 0, 'note' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['days']);
    sePost($b, ['type' => 'extension', 'days' => 367, 'note' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['days']);

    $res = sePost($b, ['type' => 'extension', 'days' => 10, 'note' => 'Network outage', 'amount' => 5000])->assertCreated();

    expect($res->json('data.entry.type'))->toBe('extension')
        ->and($res->json('data.entry.period_start'))->toBe($endsAt->copy()->addDay()->toDateString())
        ->and($res->json('data.entry.period_end'))->toBe($endsAt->copy()->addDays(10)->toDateString())
        ->and((float) $res->json('data.entry.amount'))->toBe(0.0)
        ->and($res->json('data.entry.note'))->toBe('Network outage')
        ->and($res->json('data.access.ends_at'))->toBe($endsAt->copy()->addDays(10)->toDateString());
});

it('an add-on does not change endsAt and defaults its period to today through endsAt', function () {
    $b = seActiveBusiness();
    $endsAt = seToday()->addMonthNoOverflow()->subDay();

    sePost($b, ['type' => 'addon', 'addon_type' => 'branch', 'addon_quantity' => 0, 'amount' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['addon_quantity']);
    sePost($b, ['type' => 'addon', 'addon_type' => 'printer', 'addon_quantity' => 1, 'amount' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['addon_type']);
    sePost($b, ['type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => 100, 'amount' => 5000])
        ->assertUnprocessable()->assertJsonValidationErrors(['payment_method', 'paid_at']);

    $res = sePost($b, ['type' => 'addon', 'addon_type' => 'branch', 'addon_quantity' => 2, 'amount' => 20000,
        'payment_method' => 'airtel_money', 'paid_at' => seToday()->toDateString()])->assertCreated();

    expect($res->json('data.entry.addon_type'))->toBe('branch')
        ->and($res->json('data.entry.addon_quantity'))->toBe(2)
        ->and($res->json('data.entry.period_start'))->toBe(seToday()->toDateString())
        ->and($res->json('data.entry.period_end'))->toBe($endsAt->toDateString())
        ->and($res->json('data.access.ends_at'))->toBe($endsAt->toDateString())
        ->and($b->fresh()->plan_id)->toBe(sePlanId('business'));
});

it('voiding the only paid entry makes the business read-only again; voiding twice is rejected', function () {
    $b = seActiveBusiness();
    $entry = SubscriptionEntry::where('business_id', $b->id)->sole();
    $sa = User::factory()->superAdmin()->create();
    $headers = seHeaders($sa);

    $this->postJson("/api/v1/platform/entries/{$entry->id}/void", [], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['reason']);

    $res = $this->postJson("/api/v1/platform/entries/{$entry->id}/void", ['reason' => 'Wrong business'], $headers)->assertOk();
    expect($res->json('data.entry.void_reason'))->toBe('Wrong business')
        ->and($res->json('data.entry.voided_by'))->toBe($sa->id)
        ->and($res->json('data.entry.voided_at'))->not->toBeNull()
        ->and($res->json('data.access.status'))->toBe('read_only');

    $fresh = $entry->fresh();
    expect($fresh->voided_at)->not->toBeNull()
        ->and($fresh->voided_by)->toBe($sa->id)
        ->and($fresh->void_reason)->toBe('Wrong business');

    $this->postJson("/api/v1/platform/entries/{$entry->id}/void", ['reason' => 'Again'], seHeaders($sa))
        ->assertUnprocessable();
    expect($entry->fresh()->void_reason)->toBe('Wrong business');
});

it('add days on a read-only business counts from today and makes it active', function () {
    [$b] = seWizard();
    $b->update(['trial_ends_at' => seToday()->subDays(30)->toDateString()]);

    $res = sePost($b, ['type' => 'extension', 'days' => 10, 'note' => 'Goodwill after outage'])->assertCreated();

    expect($res->json('data.entry.period_start'))->toBe(seToday()->toDateString())
        ->and($res->json('data.entry.period_end'))->toBe(seToday()->addDays(9)->toDateString())
        ->and($res->json('data.access.ends_at'))->toBe(seToday()->addDays(9)->toDateString())
        ->and($res->json('data.access.status'))->toBe('active');
});

it('voiding the newest subscription reverts the plan to the latest remaining subscription', function () {
    $b = seActiveBusiness(); // business plan, monthly from today
    sePost($b, ['type' => 'subscription', 'plan_id' => sePlanId('professional'), 'billing_cycle' => 'monthly',
        'amount' => 75000, 'payment_method' => 'cash', 'paid_at' => seToday()->toDateString()])->assertCreated();
    expect($b->fresh()->plan_id)->toBe(sePlanId('professional'));
    $newer = SubscriptionEntry::where('business_id', $b->id)->orderByDesc('id')->first();

    $headers = seHeaders(User::factory()->superAdmin()->create());
    $this->postJson("/api/v1/platform/entries/{$newer->id}/void", ['reason' => 'Wrong plan'], $headers)->assertOk();
    expect($b->fresh()->plan_id)->toBe(sePlanId('business'));

    // Voiding the last remaining subscription leaves the plan as it is.
    $older = SubscriptionEntry::where('business_id', $b->id)->notVoided()->sole();
    $this->postJson("/api/v1/platform/entries/{$older->id}/void", ['reason' => 'Refunded'], seHeaders(User::factory()->superAdmin()->create()))->assertOk();
    expect($b->fresh()->plan_id)->toBe(sePlanId('business'));
});

it('monthly periods at month end do not overflow', function () {
    $b = seActiveBusiness();
    $body = ['type' => 'subscription', 'plan_id' => sePlanId('business'), 'billing_cycle' => 'monthly',
        'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => '2026-11-27'];

    expect(sePost($b, $body + ['period_start' => '2027-01-31'])->assertCreated()->json('data.entry.period_end'))->toBe('2027-02-27')
        ->and(sePost($b, $body + ['period_start' => '2027-03-31'])->assertCreated()->json('data.entry.period_end'))->toBe('2027-04-29');
});

it('a renewal on the business current plan is allowed after that plan is deactivated', function () {
    $b = seActiveBusiness(); // business plan
    $other = seActiveBusiness();
    $other->update(['plan_id' => sePlanId('starter')]);
    Plan::whereKey(sePlanId('business'))->update(['is_active' => false]);

    sePost($b, ['type' => 'subscription', 'plan_id' => sePlanId('business'), 'billing_cycle' => 'monthly',
        'amount' => 40000, 'payment_method' => 'cash', 'paid_at' => seToday()->toDateString()])->assertCreated();

    // Another business on a different plan still can't move to the deactivated plan.
    sePost($other, ['type' => 'subscription', 'plan_id' => sePlanId('business'), 'billing_cycle' => 'monthly', 'amount' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['plan_id']);
});

it('non-super-admins get 403 on entry, plan and revenue routes', function () {
    $b = Business::findOrFail(1);
    $entryId = SubscriptionEntry::where('business_id', 1)->value('id');
    $planId = sePlanId('business');
    $headers = seHeaders(User::factory()->admin()->create());
    $count = SubscriptionEntry::count();

    $this->postJson("/api/v1/platform/businesses/{$b->id}/entries", ['type' => 'extension', 'days' => 5, 'note' => 'x'], $headers)->assertForbidden();
    $this->postJson("/api/v1/platform/entries/{$entryId}/void", ['reason' => 'x'], $headers)->assertForbidden();
    $this->getJson('/api/v1/platform/plans', $headers)->assertForbidden();
    $this->putJson("/api/v1/platform/plans/{$planId}", ['name' => 'x'], $headers)->assertForbidden();
    $this->getJson('/api/v1/platform/revenue', $headers)->assertForbidden();

    expect(SubscriptionEntry::count())->toBe($count)
        ->and(SubscriptionEntry::whereKey($entryId)->value('voided_at'))->toBeNull();
});

// --- SMS packs (SRS decision 5, 17 Dec 2026): 100 SMS = TZS 10,000, the same for every business ---

it('sells SMS only in whole packs at the one pack price', function () {
    $b = seActiveBusiness();
    $paid = ['payment_method' => 'cash', 'paid_at' => seToday()->toDateString()];

    sePost($b, ['type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => 150, 'amount' => 15000] + $paid)
        ->assertUnprocessable()->assertJsonPath('errors.addon_quantity.0', 'SMS are sold in packs of 100.');
    sePost($b, ['type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => 200, 'amount' => 15000] + $paid)
        ->assertUnprocessable()->assertJsonPath('errors.amount.0', '2 packs of 100 SMS cost TZS 20,000.');

    sePost($b, ['type' => 'addon', 'addon_type' => 'sms', 'addon_quantity' => 200, 'amount' => 20000] + $paid)
        ->assertCreated()->assertJsonPath('data.entry.addon_quantity', 200);

    // Other add-ons keep a free amount.
    sePost($b, ['type' => 'addon', 'addon_type' => 'user', 'addon_quantity' => 1, 'amount' => 7777] + $paid)->assertCreated();
});

it('shows the SMS pack on the business detail', function () {
    $b = seActiveBusiness();
    $sa = User::factory()->superAdmin()->create();

    test()->getJson("/api/v1/platform/businesses/{$b->id}", seHeaders($sa))->assertOk()
        ->assertJsonPath('data.sms_pack.size', 100)
        ->assertJsonPath('data.sms_pack.price', 10000);
});
