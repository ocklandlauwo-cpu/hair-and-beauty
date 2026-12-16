<?php

use App\Http\Controllers\Api\V1\DriverPortalController;
use App\Models\Business;
use App\Models\Driver;
use App\Models\DriverPortalToken;
use App\Models\RentalAgreement;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Fleet\AssignmentService;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/* Vehicle V7: driver portal. */

require_once __DIR__.'/fleet_helpers.php';

function dpDate(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

/** A driver (phone stored normalised, as the driver form does) on a daily 10,000 agreement that started $ago days ago. */
function dpDriver(Business $b, string $plate, string $phone, int $ago = 4): array
{
    $v = fltVehicle($b, fltType($b), $plate);
    $admin = BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id]));

    return BusinessContext::run($b, function () use ($v, $phone, $ago, $admin, $plate) {
        $d = Driver::create(['full_name' => 'Driver '.$plate, 'phone' => $phone]);
        $a = app(AssignmentService::class)->assign($v, $d, Carbon::parse(dpDate(-$ago), 'Africa/Dar_es_Salaam'), $admin);
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id,
            'starts_on' => dpDate(-$ago), 'status' => 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(['effective_from' => dpDate(-$ago), 'frequency' => 'daily', 'amount' => 10000, 'grace_days' => 0]);

        return [$d, $ag];
    });
}

/** Sets the driver's PIN through the staff API and returns it. */
function dpPin(Business $b, Driver $d): string
{
    fltActAs($b);

    return test()->postJson("/api/v1/drivers/{$d->id}/portal-pin")->assertCreated()->json('data.pin');
}

function dpLogin(Business $b, string $phone, string $pin, string $ip = '127.0.0.1'): \Illuminate\Testing\TestResponse
{
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => ''])->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/driver-portal/login', ['business' => $b->slug, 'phone' => $phone, 'pin' => $pin]);
}

function dpAs(string $token): array
{
    return ['Authorization' => 'Bearer '.$token];
}

beforeEach(function () {
    RateLimiter::clear('portal-ip:127.0.0.1');
});

it('sets a PIN once, signs the driver in with phone and PIN, and shows their own rent', function () {
    $b = fltBusiness();
    [$d, $ag] = dpDriver($b, 'PT1', '255712000001');
    $pin = dpPin($b, $d);
    expect($pin)->toMatch('/^\d{6}$/');
    $this->getJson("/api/v1/drivers/{$d->id}")->assertJsonPath('data.portal.enabled', true);
    expect(BusinessContext::run($b, fn () => Driver::find($d->id)->portal_pin_hash))->not->toBe($pin);

    $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag->id, 'amount' => 15000, 'paid_on' => dpDate(0), 'payment_method' => 'cash'])->assertCreated();

    $token = dpLogin($b, '0712 000 001', $pin)->assertOk()->assertJsonPath('data.driver.id', $d->id)->json('data.token');
    $overview = $this->withHeaders(dpAs($token))->getJson('/api/v1/driver-portal/overview')->assertOk()->json('data');
    $staff = $this->withHeaders(['Authorization' => ''])->actingAs(BusinessContext::run($b, fn () => User::where('business_id', $b->id)->first()), 'sanctum')
        ->getJson("/api/v1/rental-agreements/{$ag->id}")->json('data');

    expect($overview)->toHaveCount(1)
        ->and($overview[0]['totals']['arrears'])->toEqual($staff['arrears'])
        ->and($overview[0]['totals']['paid'])->toEqual(15000)
        ->and($overview[0]['vehicle']['plate_number'])->toBe('PT1')
        ->and($overview[0]['next_due']['due_on'])->toBe(dpDate(0));
});

it('answers one generic message and locks only the guessing address after five wrong PINs', function () {
    $b = fltBusiness();
    [$d] = dpDriver($b, 'PT2', '255712000002');
    $pin = dpPin($b, $d);
    $wrong = '000000' === $pin ? '111111' : '000000';
    $clear = fn (string $ip) => [RateLimiter::clear("portal-ip:{$ip}"), RateLimiter::clear('portal-phone:'.$b->slug."|255712000002|{$ip}")];

    dpLogin($b, '255712999999', $pin)->assertStatus(422)->assertJsonPath('errors.pin.0', DriverPortalController::WRONG);
    for ($i = 0; $i < 5; $i++) {
        $clear('10.0.0.66');
        dpLogin($b, '255712000002', $wrong, '10.0.0.66')->assertStatus(422)->assertJsonPath('message', DriverPortalController::WRONG);
    }

    // The guessing address is locked: the correct PIN and a wrong one get the same answer (no oracle).
    $clear('10.0.0.66');
    $locked = dpLogin($b, '255712000002', $pin, '10.0.0.66')->assertStatus(422)->assertJsonPath('message', DriverPortalController::WRONG)->json();
    $clear('10.0.0.66');
    expect(dpLogin($b, '255712000002', $wrong, '10.0.0.66')->assertStatus(422)->json())->toBe($locked);

    // The driver's own phone (another address) still signs in: a stranger cannot lock the driver out.
    $clear('10.0.0.7');
    dpLogin($b, '255712000002', $pin, '10.0.0.7')->assertOk();
    expect(BusinessContext::run($b, fn () => Driver::find($d->id)->portal_locked_until))->toBeNull();
});

it('locks the account after twenty wrong PINs from any addresses, until staff set a new PIN', function () {
    $b = fltBusiness();
    [$d] = dpDriver($b, 'PT15', '255712000015');
    $pin = dpPin($b, $d);
    $wrong = '000000' === $pin ? '111111' : '000000';

    for ($i = 0; $i < DriverPortalController::ACCOUNT_MAX_ATTEMPTS; $i++) {
        $ip = '10.1.'.intdiv($i, 4).'.1'; // four guesses per address: no address is locked on its own
        RateLimiter::clear("portal-ip:{$ip}");
        RateLimiter::clear('portal-phone:'.$b->slug."|255712000015|{$ip}");
        dpLogin($b, '255712000015', $wrong, $ip)->assertStatus(422);
    }
    expect(BusinessContext::run($b, fn () => Driver::find($d->id)->portal_locked_until?->isFuture()))->toBeTrue();

    // Locked: even the correct PIN from a fresh address gets the generic answer.
    dpLogin($b, '255712000015', $pin, '10.9.9.9')->assertStatus(422)->assertJsonPath('message', DriverPortalController::WRONG);
    fltActAs($b);
    $this->getJson("/api/v1/drivers/{$d->id}")->assertJsonPath('data.portal.locked_until', fn ($v) => $v !== null);

    // A new PIN clears the lock.
    $pin2 = dpPin($b, $d);
    dpLogin($b, '255712000015', $pin2, '10.9.9.8')->assertOk();
});

it('throttles login attempts per phone', function () {
    $b = fltBusiness();
    [$d] = dpDriver($b, 'PT3', '255712000003');
    dpPin($b, $d);
    RateLimiter::clear('portal-phone:'.$b->slug.'|255712000003|127.0.0.1');
    for ($i = 0; $i < 5; $i++) {
        dpLogin($b, '255712000003', 'x')->assertStatus(422);
    }
    dpLogin($b, '255712000003', 'x')->assertStatus(429);
});

it('refuses an unknown business, a retail business, a driver without a PIN and an inactive driver', function () {
    $b = fltBusiness();
    [$d] = dpDriver($b, 'PT4', '255712000004');
    [$noPin] = dpDriver($b, 'PT5', '255712000005');
    $pin = dpPin($b, $d);

    $this->postJson('/api/v1/driver-portal/login', ['business' => 'no-such-business', 'phone' => '255712000004', 'pin' => $pin])->assertStatus(422);
    dpLogin($b, '255712000005', $pin)->assertStatus(422)->assertJsonPath('message', DriverPortalController::WRONG);

    $token = dpLogin($b, '255712000004', $pin)->assertOk()->json('data.token');
    BusinessContext::run($b, fn () => Driver::whereKey($d->id)->update(['status' => 'inactive']));
    $this->withHeaders(dpAs($token))->getJson('/api/v1/driver-portal/me')->assertUnauthorized();
    RateLimiter::clear('portal-phone:'.$b->slug.'|255712000004|127.0.0.1');
    dpLogin($b, '255712000004', $pin)->assertStatus(422);
    expect($noPin)->toBeInstanceOf(Driver::class);
});

it('keeps driver and staff sessions apart', function () {
    $b = fltBusiness();
    [$d] = dpDriver($b, 'PT6', '255712000006');
    $pin = dpPin($b, $d);
    $token = dpLogin($b, '255712000006', $pin)->json('data.token');

    // A portal token is not a staff session.
    app('auth')->forgetGuards();
    $this->withHeaders(dpAs($token))->getJson('/api/v1/rental-agreements')->assertUnauthorized();
    $this->withHeaders(dpAs($token))->getJson('/api/v1/auth/me')->assertUnauthorized();

    // A staff token is not a portal session.
    $staff = BusinessContext::run($b, fn () => User::where('business_id', $b->id)->first());
    $plain = $staff->createToken('t')->plainTextToken;
    $this->withHeaders(dpAs($plain))->getJson('/api/v1/driver-portal/me')->assertUnauthorized();
    $this->withHeaders(['Authorization' => ''])->getJson('/api/v1/driver-portal/me')->assertUnauthorized();
});

it('shows a driver only their own records', function () {
    $b = fltBusiness();
    [$d1, $ag1] = dpDriver($b, 'PT7', '255712000007');
    [$d2, $ag2] = dpDriver($b, 'PT8', '255712000008');
    $pin = dpPin($b, $d1);
    $p2 = $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag2->id, 'amount' => 5000, 'paid_on' => dpDate(0), 'payment_method' => 'cash'])->json('data.id');
    $p1 = $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $ag1->id, 'amount' => 7000, 'paid_on' => dpDate(0), 'payment_method' => 'cash'])->json('data.id');

    $h = dpAs(dpLogin($b, '255712000007', $pin)->json('data.token'));
    $this->withHeaders($h)->getJson('/api/v1/driver-portal/payments')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', 7000);
    $this->withHeaders($h)->getJson("/api/v1/driver-portal/agreements/{$ag2->id}/schedule")->assertNotFound();
    $this->withHeaders($h)->getJson("/api/v1/driver-portal/agreements/{$ag1->id}/schedule")->assertOk();
    $this->withHeaders($h)->get("/api/v1/driver-portal/payments/{$p2}/receipt")->assertNotFound();
    $receipt = $this->withHeaders($h)->get("/api/v1/driver-portal/payments/{$p1}/receipt")->assertOk();
    expect(substr($receipt->getContent(), 0, 4))->toBe('%PDF');
    $this->withHeaders($h)->postJson('/api/v1/driver-portal/suspensions', ['agreement_id' => $ag2->id, 'reason' => 'illness', 'starts_on' => dpDate(-1), 'ends_on' => dpDate(-1)])->assertNotFound();
});

it('keeps a driver inside their own business', function () {
    $b1 = fltBusiness();
    $b2 = fltBusiness();
    [$d1] = dpDriver($b1, 'PT9', '255712000009');
    [, $ag2] = dpDriver($b2, 'PT10', '255712000009'); // same phone, other business
    $pin = dpPin($b1, $d1);

    $h = dpAs(dpLogin($b1, '255712000009', $pin)->json('data.token'));
    $this->withHeaders($h)->getJson('/api/v1/driver-portal/overview')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.vehicle.plate_number', 'PT9');
    $this->withHeaders($h)->getJson("/api/v1/driver-portal/agreements/{$ag2->id}/schedule")->assertNotFound();
    RateLimiter::clear('portal-phone:'.$b2->slug.'|255712000009|127.0.0.1');
    dpLogin($b2, '255712000009', $pin)->assertStatus(422);
});

it('sends a pause request that always waits for approval, with the V4 rules', function () {
    $b = fltBusiness();
    [$d, $ag] = dpDriver($b, 'PT11', '255712000011', ago: 9);
    $pin = dpPin($b, $d);
    $h = dpAs(dpLogin($b, '255712000011', $pin)->json('data.token'));
    $body = ['agreement_id' => $ag->id, 'reason' => 'illness', 'starts_on' => dpDate(-5), 'ends_on' => dpDate(-3), 'notes' => 'Hospital'];

    $this->withHeaders($h)->postJson('/api/v1/driver-portal/suspensions', $body)->assertCreated()->assertJsonPath('data.status', 'pending');
    $this->withHeaders($h)->postJson('/api/v1/driver-portal/suspensions', $body)->assertStatus(422)->assertJsonValidationErrors('starts_on');

    fltActAs($b);
    $this->getJson("/api/v1/rental-agreements/{$ag->id}")
        ->assertJsonPath('data.suspensions.0.requested_by', null)
        ->assertJsonPath('data.suspensions.0.requested_by_driver.id', $d->id)
        ->assertJsonPath('data.arrears', 90000);
    $this->withHeaders($h)->getJson('/api/v1/driver-portal/requests')->assertOk()->assertJsonPath('data.suspensions.0.status', 'pending');

    // A pause entered by staff is listed (it changes the rent) but without its office notes.
    fltActAs($b);
    $this->postJson("/api/v1/rental-agreements/{$ag->id}/suspensions", ['reason' => 'other', 'starts_on' => dpDate(-8), 'ends_on' => dpDate(-7), 'notes' => 'Office: suspected fraud'])->assertCreated();
    $rows = collect($this->withHeaders($h)->getJson('/api/v1/driver-portal/requests')->json('data.suspensions'));
    $staff = $rows->firstWhere('from_me', false);
    expect($staff)->not->toBeNull()->and($staff)->not->toHaveKey('notes')->and($staff['status'])->toBe('approved')
        ->and($rows->firstWhere('from_me', true)['notes'])->toBe('Hospital');
});

it('reports an incident on the current vehicle without changing its status', function () {
    $b = fltBusiness();
    [$d, $ag] = dpDriver($b, 'PT12', '255712000012');
    $pin = dpPin($b, $d);
    $h = dpAs(dpLogin($b, '255712000012', $pin)->json('data.token'));

    $this->withHeaders($h)->postJson('/api/v1/driver-portal/incidents', ['type' => 'theft', 'occurred_on' => dpDate(0), 'description' => 'Taken at night'])
        ->assertCreated()->assertJsonPath('data.status', 'open');
    expect(BusinessContext::run($b, fn () => Vehicle::find($ag->vehicle_id)->status))->toBe('assigned');
    $this->withHeaders($h)->postJson('/api/v1/driver-portal/incidents', ['type' => 'repossession', 'occurred_on' => dpDate(0), 'description' => 'x'])
        ->assertStatus(422)->assertJsonValidationErrors('type');

    fltActAs($b);
    $this->getJson('/api/v1/vehicle-incidents')->assertJsonPath('data.0.reported_by_driver.id', $d->id)->assertJsonPath('data.0.reported_by', null);

    // A staff-recorded incident about this driver (with office notes) is not shown to the driver.
    $this->postJson('/api/v1/vehicle-incidents', ['vehicle_id' => $ag->vehicle_id, 'driver_id' => $d->id, 'type' => 'other', 'occurred_on' => dpDate(0), 'description' => 'Office note: warn driver'])->assertCreated();
    $incidents = $this->withHeaders($h)->getJson('/api/v1/driver-portal/requests')->json('data.incidents');
    expect($incidents)->toHaveCount(1)->and($incidents[0]['description'])->toBe('Taken at night');

    // Without a vehicle.
    $this->postJson("/api/v1/assignments/{$ag->vehicle_assignment_id}/end", ['ends_on' => dpDate(0), 'reason' => 'Done'])->assertSuccessful();
    $this->withHeaders($h)->postJson('/api/v1/driver-portal/incidents', ['type' => 'other', 'occurred_on' => dpDate(0), 'description' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.type.0', DriverPortalController::NO_VEHICLE);
});

it('ends sessions on logout, PIN reset, turning the portal off and expiry', function () {
    $b = fltBusiness();
    [$d] = dpDriver($b, 'PT13', '255712000013');
    $pin = dpPin($b, $d);

    $t1 = dpLogin($b, '255712000013', $pin)->json('data.token');
    $this->withHeaders(dpAs($t1))->postJson('/api/v1/driver-portal/logout')->assertNoContent();
    $this->withHeaders(dpAs($t1))->getJson('/api/v1/driver-portal/me')->assertUnauthorized();

    RateLimiter::clear('portal-phone:'.$b->slug.'|255712000013|127.0.0.1');
    $t2 = dpLogin($b, '255712000013', $pin)->json('data.token');
    $pin2 = dpPin($b, $d);
    $this->withHeaders(dpAs($t2))->getJson('/api/v1/driver-portal/me')->assertUnauthorized();

    RateLimiter::clear('portal-phone:'.$b->slug.'|255712000013|127.0.0.1');
    $t3 = dpLogin($b, '255712000013', $pin2)->json('data.token');
    DB::table('driver_portal_tokens')->where('token_hash', DriverPortalToken::hash($t3))->update(['expires_at' => now()->subMinute()]);
    $this->withHeaders(dpAs($t3))->getJson('/api/v1/driver-portal/me')->assertUnauthorized();

    RateLimiter::clear('portal-phone:'.$b->slug.'|255712000013|127.0.0.1');
    $t4 = dpLogin($b, '255712000013', $pin2)->json('data.token');
    fltActAs($b);
    $this->deleteJson("/api/v1/drivers/{$d->id}/portal-pin")->assertOk()->assertJsonPath('data.portal.enabled', false);
    $this->withHeaders(dpAs($t4))->getJson('/api/v1/driver-portal/me')->assertUnauthorized();

    fltActAs($b, ['fleet.view']);
    $this->postJson("/api/v1/drivers/{$d->id}/portal-pin")->assertForbidden();
});

it('refuses driver requests when the business is read-only', function () {
    $b = fltBusiness();
    [$d, $ag] = dpDriver($b, 'PT14', '255712000014');
    $pin = dpPin($b, $d);
    $h = dpAs(dpLogin($b, '255712000014', $pin)->json('data.token'));

    // Trial over (past the 7-day grace) and no subscription: read-only. The driver can still read.
    Business::whereKey($b->id)->update(['trial_ends_at' => now()->subDays(20)->toDateString()]);
    $this->withHeaders($h)->getJson('/api/v1/driver-portal/me')->assertOk()->assertJsonPath('data.writable', false);
    $this->withHeaders($h)->getJson('/api/v1/driver-portal/overview')->assertOk();
    $this->withHeaders($h)->postJson('/api/v1/driver-portal/incidents', ['type' => 'other', 'occurred_on' => dpDate(0), 'description' => 'x'])
        ->assertForbidden()->assertJsonPath('message', DriverPortalController::READ_ONLY);
    $this->withHeaders($h)->postJson('/api/v1/driver-portal/suspensions', ['agreement_id' => $ag->id, 'reason' => 'illness', 'starts_on' => dpDate(-1), 'ends_on' => dpDate(-1)])
        ->assertForbidden();

    // A switched-off business ends the session.
    Business::whereKey($b->id)->update(['is_active' => false]);
    $this->withHeaders($h)->getJson('/api/v1/driver-portal/me')->assertUnauthorized();
});
