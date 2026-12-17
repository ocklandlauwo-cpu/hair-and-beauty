<?php

use App\Models\Business;
use App\Models\Plan;
use App\Models\Role;
use App\Models\SmsMessage;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

function smsApiBusiness(string $plan = 'business', array $over = []): Business
{
    return paidThroughTrialEnd(Business::create($over + [
        'name' => 'SmsApi Biz', 'slug' => 'smsapi-'.uniqid(), 'industry' => 'retail', 'owner_name' => 'O',
        'is_active' => true, 'plan_id' => Plan::where('code', $plan)->value('id'),
        'trial_ends_at' => '2027-06-30', 'modules' => Business::MODULES,
    ])->refresh());
}

function smsApiUser(Business $b, string $base = 'admin', ?Role $role = null): User
{
    $shop = BusinessContext::run($b, fn () => DB::table('locations')->insertGetId([
        'name' => 'Shop '.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]));
    $attrs = ['business_id' => $b->id, 'location_id' => $base === 'seller' ? $shop : null];
    if ($role) {
        $attrs['role_id'] = $role->id;
    }

    return User::factory()->{$base === 'store_keeper' ? 'storeKeeper' : $base}()->create($attrs);
}

/** @return list<int> client ids */
function smsApiClients(Business $b, array $phones): array
{
    return BusinessContext::run($b, function () use ($phones) {
        $shop = DB::table('locations')->insertGetId([
            'name' => 'CShop '.uniqid(), 'type' => 'shop', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return array_map(fn ($p) => DB::table('clients')->insertGetId([
            'location_id' => $shop, 'name' => 'Client '.uniqid(), 'phone' => $p, 'created_at' => now(), 'updated_at' => now(),
        ]), $phones);
    });
}

function smsApiBeemOk(): void
{
    Http::fake(['*' => Http::response(['successful' => true, 'request_id' => 'req-9', 'valid' => 1, 'invalid' => 0], 200)]);
}

function smsApiRows(Business $b): array
{
    return BusinessContext::run($b, fn () => SmsMessage::orderBy('id')->get()->all());
}

beforeEach(function () {
    config([
        'services.beem.url' => 'https://beem.test/v1/send',
        'services.beem.key' => 'k', 'services.beem.secret' => 's', 'services.beem.sender' => 'TEST',
    ]);
    Http::preventStrayRequests();
});

it('an admin sends to two clients and gets two customer rows', function () {
    smsApiBeemOk();
    $b = smsApiBusiness();
    [$c1, $c2] = smsApiClients($b, ['0712 000 001', '0712 000 002']);
    Sanctum::actingAs(smsApiUser($b));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$c1, $c2]])
        ->assertCreated()
        ->assertJsonPath('data.sent', 2)
        ->assertJsonPath('data.skipped', 0);

    $rows = smsApiRows($b);
    expect($rows)->toHaveCount(2)
        ->and(collect($rows)->pluck('kind')->unique()->all())->toBe(['customer'])
        ->and(collect($rows)->pluck('client_id')->all())->toBe([$c1, $c2]);
});

it('sends once to a phone shared by several selected clients', function () {
    smsApiBeemOk();
    $b = smsApiBusiness();
    [$c1, $c2, $c3] = smsApiClients($b, ['0712 000 001', '+255712000001', '0712 000 003']);
    Sanctum::actingAs(smsApiUser($b));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$c1, $c2, $c3]])
        ->assertCreated()
        ->assertJsonPath('data.sent', 2)
        ->assertJsonPath('data.skipped', 1);

    $rows = collect(smsApiRows($b))->keyBy('client_id');
    expect($rows)->toHaveCount(3)
        ->and($rows[$c1]->status)->toBe('sent')
        ->and($rows[$c2]->status)->toBe('skipped')->and($rows[$c2]->error)->toBe('Duplicate phone')->and($rows[$c2]->phone)->toBe('255712000001')
        ->and($rows[$c3]->status)->toBe('sent');
    Http::assertSentCount(1);
});

it('a seller without sms.send is refused', function () {
    $b = smsApiBusiness();
    [$c1] = smsApiClients($b, ['0712 000 001']);
    Sanctum::actingAs(smsApiUser($b, 'seller'));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$c1]])->assertForbidden();
    expect(smsApiRows($b))->toBe([]);
});

it('a custom admin role granted sms.send can send', function () {
    smsApiBeemOk();
    $b = smsApiBusiness();
    [$c1] = smsApiClients($b, ['0712 000 001']);
    $role = BusinessContext::run($b, fn () => Role::create([
        'name' => 'Messenger', 'base_role' => 'admin', 'permissions' => ['sms.send'], 'is_builtin' => false,
    ]));
    Sanctum::actingAs(smsApiUser($b, 'admin', $role));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$c1]])->assertCreated();
});

it('a custom admin role without sms.send is refused', function () {
    $b = smsApiBusiness();
    [$c1] = smsApiClients($b, ['0712 000 001']);
    $role = BusinessContext::run($b, fn () => Role::create([
        'name' => 'NoSms', 'base_role' => 'admin', 'permissions' => ['users.manage'], 'is_builtin' => false,
    ]));
    Sanctum::actingAs(smsApiUser($b, 'admin', $role));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$c1]])->assertForbidden();
});

it('refuses with sms_disabled on a plan without SMS', function () {
    $b = smsApiBusiness('starter');
    [$c1] = smsApiClients($b, ['0712 000 001']);
    Sanctum::actingAs(smsApiUser($b));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$c1]])
        ->assertUnprocessable()->assertJsonPath('code', 'sms_disabled');
    Http::assertNothingSent();
});

it('refuses when the customers module is off', function () {
    $b = smsApiBusiness('business', ['modules' => array_values(array_diff(Business::MODULES, ['customers']))]);
    Sanctum::actingAs(smsApiUser($b));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [1]])
        ->assertForbidden()->assertJsonPath('code', 'module_disabled');
});

it('refuses with sms_not_enough and the copy, sending nothing', function () {
    $b = smsApiBusiness(); // 40 a month
    $ids = smsApiClients($b, array_map(fn ($i) => sprintf('0712 100 %03d', $i), range(1, 41)));
    Sanctum::actingAs(smsApiUser($b));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => $ids])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'sms_not_enough')
        ->assertJsonPath('needed', 41)
        ->assertJsonPath('left', 40)
        ->assertJsonPath('message', 'You need 41 SMS but have 40 left.');
    Http::assertNothingSent();
    expect(smsApiRows($b))->toBe([]);
});

it('rejects another business client id on client_ids', function () {
    $b = smsApiBusiness();
    $other = smsApiBusiness();
    [$mine] = smsApiClients($b, ['0712 000 001']);
    [$theirs] = smsApiClients($other, ['0712 000 002']);
    Sanctum::actingAs(smsApiUser($b));

    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$mine, $theirs]])
        ->assertUnprocessable()->assertJsonValidationErrors('client_ids.1');
    Http::assertNothingSent();
    expect(smsApiRows($b))->toBe([])->and(smsApiRows($other))->toBe([]);
});

it('validates the message and client_ids', function () {
    $b = smsApiBusiness();
    [$c1] = smsApiClients($b, ['0712 000 001']);
    Sanctum::actingAs(smsApiUser($b));

    $this->postJson('/api/v1/sms/customers', [])->assertUnprocessable()->assertJsonValidationErrors(['message', 'client_ids']);
    $this->postJson('/api/v1/sms/customers', ['message' => str_repeat('a', 613), 'client_ids' => [$c1]])->assertUnprocessable()->assertJsonValidationErrors('message');
    $this->postJson('/api/v1/sms/customers', ['message' => 'Hi', 'client_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('client_ids');
});

it('usage and messages show this business only', function () {
    smsApiBeemOk();
    $b = smsApiBusiness();
    $other = smsApiBusiness();
    [$c1] = smsApiClients($b, ['0712 000 001']);
    [$o1] = smsApiClients($other, ['0712 000 009']);
    $admin = smsApiUser($b);

    Sanctum::actingAs(smsApiUser($other));
    $this->postJson('/api/v1/sms/customers', ['message' => 'Other msg', 'client_ids' => [$o1]])->assertCreated();

    Sanctum::actingAs($admin);
    $this->postJson('/api/v1/sms/customers', ['message' => 'Hello', 'client_ids' => [$c1]])->assertCreated();

    $this->getJson('/api/v1/sms/usage')->assertOk()
        ->assertJsonPath('data.allowance', 40)->assertJsonPath('data.allowance_used', 1)->assertJsonPath('data.left', 39)
        ->assertJsonPath('data.enabled', true);

    $res = $this->getJson('/api/v1/sms/messages')->assertOk();
    expect($res->json('data'))->toHaveCount(1);
    $row = $res->json('data.0');
    expect(array_keys($row))->toEqualCanonicalizing(['id', 'kind', 'phone', 'label', 'segments', 'status', 'error', 'created_at'])
        ->and($row['phone'])->toBe('255712000001')->and($row['kind'])->toBe('customer')->and($row['status'])->toBe('sent')
        ->and($row['label'])->toStartWith('Client ');
});

it('a seller cannot read usage or messages', function () {
    $b = smsApiBusiness();
    Sanctum::actingAs(smsApiUser($b, 'seller'));

    $this->getJson('/api/v1/sms/usage')->assertForbidden();
    $this->getJson('/api/v1/sms/messages')->assertForbidden();
});

it('the platform business show includes sms', function () {
    $b = smsApiBusiness();
    Sanctum::actingAs(User::factory()->superAdmin()->create());

    $this->getJson("/api/v1/platform/businesses/{$b->id}")->assertOk()
        ->assertJsonPath('data.sms.allowance', 40)->assertJsonPath('data.sms.left', 40);
});
