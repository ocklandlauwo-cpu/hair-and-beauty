<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\Plan;
use App\Models\RentalAgreement;
use App\Models\SmsMessage;
use App\Models\User;
use App\Models\VehicleAssignment;
use App\Services\Rent\RentLedger;
use App\Services\Rent\RentPayments;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/* Vehicle V3: payment approval, receipt numbers, payment SMS and receipts. */

require_once __DIR__.'/fleet_helpers.php';

const APV_RECORDER = ['rent.view', 'payments.record'];

function apvDate(int $offsetDays): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offsetDays)->toDateString();
}

/** A daily 10,000 agreement that started 4 days ago: 40,000 overdue, today's 10,000 is current (not arrears). */
function apvAgreement(string $plate, ?string $phone = '0712 345 678'): array
{
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), $plate);
    $ag = BusinessContext::run($b, function () use ($v, $plate, $phone) {
        $d = Driver::create(['full_name' => 'Driver '.$plate, 'phone' => $phone]);
        $a = VehicleAssignment::create(['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => apvDate(-4)]);
        $ag = RentalAgreement::create([
            'vehicle_assignment_id' => $a->id, 'vehicle_id' => $v->id, 'driver_id' => $d->id,
            'starts_on' => apvDate(-4), 'status' => 'active', 'deposit_amount' => 0,
        ]);
        $ag->terms()->create(['effective_from' => apvDate(-4), 'frequency' => 'daily', 'amount' => 10000, 'grace_days' => 0]);

        return $ag;
    });

    return [$b, $ag];
}

function apvBody(RentalAgreement $ag, array $over = []): array
{
    return array_merge(['rental_agreement_id' => $ag->id, 'amount' => 20000, 'paid_on' => apvDate(0), 'payment_method' => 'cash'], $over);
}

function apvPaid(Business $b, RentalAgreement $ag): float
{
    return BusinessContext::run($b, fn () => RentLedger::for(RentalAgreement::find($ag->id))['totals']['paid']);
}

function apvSms(Business $b): array
{
    return BusinessContext::run($b, fn () => SmsMessage::orderBy('id')->get()->all());
}

function apvBeemOn(): void
{
    config([
        'services.beem.url' => 'https://beem.test/v1/send',
        'services.beem.key' => 'k', 'services.beem.secret' => 's', 'services.beem.sender' => 'TEST',
    ]);
    Http::fake(['*' => Http::response(['successful' => true, 'request_id' => 'req-1', 'valid' => 1, 'invalid' => 0], 200)]);
}

beforeEach(function () {
    // Beem stays unconfigured (SMS disabled) unless a test turns it on; never a real request.
    config(['services.beem.key' => null, 'services.beem.secret' => null, 'services.beem.sender' => null]);
    Http::preventStrayRequests();
});

it('keeps a payment pending when the recorder cannot approve, and it counts for nothing', function () {
    [$b, $ag] = apvAgreement('AP1');
    fltActAs($b, APV_RECORDER);

    $this->postJson('/api/v1/rent-payments', apvBody($ag))
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.receipt_no', null)
        ->assertJsonPath('sms_notice', null);

    expect(apvPaid($b, $ag))->toEqual(0);
});

it('approves on recording for an approver, numbering receipts and snapshotting arrears', function () {
    [$b, $ag] = apvAgreement('AP2');
    $admin = fltActAs($b);

    $this->postJson('/api/v1/rent-payments', apvBody($ag))
        ->assertCreated()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.receipt_no', 'RC-000001')
        ->assertJsonPath('data.approved_by.id', $admin->id)
        ->assertJsonPath('data.arrears_after', 20000)  // 40,000 overdue - 20,000
        ->assertJsonPath('data.credit_after', 0);

    $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 40000]))
        ->assertJsonPath('data.receipt_no', 'RC-000002')
        ->assertJsonPath('data.arrears_after', 0)
        ->assertJsonPath('data.credit_after', 10000);

    expect(apvPaid($b, $ag))->toEqual(60000);
});

it('lets an approver approve a pending payment once', function () {
    [$b, $ag] = apvAgreement('AP3');
    fltActAs($b, APV_RECORDER);
    $id = $this->postJson('/api/v1/rent-payments', apvBody($ag))->json('data.id');

    $this->postJson("/api/v1/rent-payments/{$id}/approve")->assertForbidden();

    $approver = fltActAs($b, ['rent.view', 'payments.approve']);
    $this->postJson("/api/v1/rent-payments/{$id}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.receipt_no', 'RC-000001')
        ->assertJsonPath('data.approved_by.id', $approver->id);
    fltActAs($b, ['rent.view', 'payments.approve']); // another approver (the same request again is a duplicate submission)
    $this->postJson("/api/v1/rent-payments/{$id}/approve")
        ->assertStatus(422)->assertJsonPath('errors.payment.0', RentPayments::NOT_PENDING_APPROVE);

    expect(apvPaid($b, $ag))->toEqual(20000);
});

it('rejects a pending payment with a reason; it cannot then be approved or voided, and frees its reference', function () {
    [$b, $ag] = apvAgreement('AP4');
    fltActAs($b, APV_RECORDER);
    $id = $this->postJson('/api/v1/rent-payments', apvBody($ag, ['reference' => 'MP-77']))->json('data.id');

    fltActAs($b, ['rent.view', 'payments.approve', 'payments.void', 'payments.record']);
    $this->postJson("/api/v1/rent-payments/{$id}/reject", [])->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson("/api/v1/rent-payments/{$id}/reject", ['reason' => 'Wrong amount'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.reject_reason', 'Wrong amount')
        ->assertJsonPath('data.receipt_no', null);

    $this->postJson("/api/v1/rent-payments/{$id}/approve")->assertStatus(422);
    $this->postJson("/api/v1/rent-payments/{$id}/reject", ['reason' => 'again'])
        ->assertStatus(422)->assertJsonPath('errors.payment.0', RentPayments::NOT_PENDING_REJECT);
    $this->postJson("/api/v1/rent-payments/{$id}/void", ['reason' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.payment.0', 'A rejected payment cannot be voided.');

    $this->postJson('/api/v1/rent-payments', apvBody($ag, ['reference' => 'mp-77']))->assertCreated();
    expect(apvPaid($b, $ag))->toEqual(20000);
});

it('voids an approved payment but keeps its receipt number', function () {
    [$b, $ag] = apvAgreement('AP5');
    fltActAs($b);
    $id = $this->postJson('/api/v1/rent-payments', apvBody($ag))->json('data.id');

    $this->postJson("/api/v1/rent-payments/{$id}/void", ['reason' => 'Bounced'])
        ->assertOk()->assertJsonPath('data.receipt_no', 'RC-000001')->assertJsonPath('data.status', 'approved');
    expect(apvPaid($b, $ag))->toEqual(0);

    // The next approval does not reuse the number.
    $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 1000]))->assertJsonPath('data.receipt_no', 'RC-000002');
});

it('numbers receipts per business', function () {
    [$b1, $ag1] = apvAgreement('AP6');
    [$b2, $ag2] = apvAgreement('AP7');

    fltActAs($b1);
    $this->postJson('/api/v1/rent-payments', apvBody($ag1))->assertJsonPath('data.receipt_no', 'RC-000001');
    $this->postJson('/api/v1/rent-payments', apvBody($ag1, ['amount' => 1000]))->assertJsonPath('data.receipt_no', 'RC-000002');
    fltActAs($b2);
    $this->postJson('/api/v1/rent-payments', apvBody($ag2))->assertJsonPath('data.receipt_no', 'RC-000001');

    expect(BusinessContext::run($b1, fn () => DB::table('rent_receipt_counters')->pluck('last_no')->all()))->toBe([2]);
});

it('lists pending payments by status and totals them on the rent list', function () {
    [$b, $ag] = apvAgreement('AP8');
    fltActAs($b, APV_RECORDER);
    $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 7000]))->assertCreated();
    $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 3000]))->assertCreated();

    $this->getJson('/api/v1/rent-payments?status=pending')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/rent-payments?status=approved')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/rent-payments?status=nope')->assertStatus(422);

    $this->getJson('/api/v1/rental-agreements')
        ->assertOk()
        ->assertJsonPath('totals.pending_count', 2)
        ->assertJsonPath('totals.pending_amount', 10000)
        ->assertJsonPath('data.0.pending', 10000)
        ->assertJsonPath('data.0.paid', 0);
});

it('texts the driver on approval, linked to the payment', function () {
    apvBeemOn();
    [$b, $ag] = apvAgreement('MC 123 ABC');
    fltActAs($b);

    $res = $this->postJson('/api/v1/rent-payments', apvBody($ag, ['paid_on' => apvDate(0)]))
        ->assertCreated()
        ->assertJsonPath('sms_notice', null)
        ->assertJsonPath('data.sms.status', 'sent');

    $rows = apvSms($b);
    $date = Carbon::parse(apvDate(0))->format('d/m/Y');
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->kind)->toBe('rent_payment')
        ->and($rows[0]->rent_payment_id)->toBe($res->json('data.id'))
        ->and($rows[0]->phone)->toBe('255712345678')
        ->and($rows[0]->message)->toBe("FLT: Tumepokea TZS 20,000 kwa MC 123 ABC tarehe {$date}. Risiti RC-000001. Deni TZS 20,000. Asante.");
});

it('writes "Hakuna deni" and "Salio la mbele" for settled and paid-ahead drivers', function () {
    apvBeemOn();
    [$b, $ag] = apvAgreement('AP9');
    fltActAs($b);

    $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 40000]))->assertCreated();
    $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 15000]))->assertCreated();

    $rows = apvSms($b);
    expect($rows[0]->message)->toContain('Hakuna deni.')
        ->and($rows[1]->message)->toContain('Salio la mbele TZS 5,000.');
});

it('keeps the approval when the SMS cannot go, and says why', function () {
    [$b, $ag] = apvAgreement('AP10');
    fltActAs($b);

    // Beem not configured: SMS is not available.
    $this->postJson('/api/v1/rent-payments', apvBody($ag))
        ->assertCreated()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.sms', null)
        ->assertJsonPath('sms_notice', 'The SMS was not sent: SMS is not available for this business.');
    expect(apvSms($b))->toBe([]);
});

it('skips a driver without a valid phone', function () {
    apvBeemOn();
    [$b, $ag] = apvAgreement('AP11', phone: '12345');
    fltActAs($b);

    $this->postJson('/api/v1/rent-payments', apvBody($ag))
        ->assertCreated()
        ->assertJsonPath('data.sms.status', 'skipped')
        ->assertJsonPath('sms_notice', 'The SMS was not sent: the driver has no valid phone number.');
});

it('sends nothing when payment SMS is turned off, and refuses a resend', function () {
    apvBeemOn();
    [$b, $ag] = apvAgreement('AP12');
    fltActAs($b);

    $this->putJson('/api/v1/business/settings', ['rent_payment_sms' => false])->assertOk()
        ->assertJsonPath('data.settings.rent_payment_sms', false);
    $id = $this->postJson('/api/v1/rent-payments', apvBody($ag))->assertCreated()->assertJsonPath('sms_notice', null)->json('data.id');
    expect(apvSms($b))->toBe([]);

    $this->postJson("/api/v1/rent-payments/{$id}/sms")
        ->assertStatus(422)->assertJsonPath('errors.payment.0', 'Payment SMS is turned off in Business Settings.');
});

it('resends a failed payment SMS', function () {
    [$b, $ag] = apvAgreement('AP13');
    fltActAs($b);
    $id = $this->postJson('/api/v1/rent-payments', apvBody($ag))->json('data.id');
    expect(apvSms($b))->toBe([]);

    apvBeemOn();
    $this->postJson("/api/v1/rent-payments/{$id}/sms")
        ->assertOk()->assertJsonPath('data.sms.status', 'sent')->assertJsonPath('sms_notice', null);
    expect(apvSms($b))->toHaveCount(1);
});

it('refuses rent_payment_sms for a retail business', function () {
    $b = Business::create([
        'name' => 'Retail', 'slug' => 'apv-retail-'.uniqid(), 'owner_name' => 'O', 'industry' => 'retail',
        'is_active' => true, 'plan_id' => Plan::where('code', 'business')->value('id'),
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    Sanctum::actingAs(BusinessContext::run($b, fn () => User::factory()->admin()->create(['business_id' => $b->id])));

    $this->putJson('/api/v1/business/settings', ['rent_payment_sms' => true])
        ->assertStatus(422)->assertJsonPath('errors.rent_payment_sms.0', 'This setting is for vehicle businesses.');
});

it('shows SMS usage to a vehicle rent viewer', function () {
    [$b] = apvAgreement('AP14');
    fltActAs($b, ['rent.view']);
    $this->getJson('/api/v1/sms/usage')->assertOk()->assertJsonStructure(['data' => ['left', 'enabled']]);

    fltActAs($b, ['fleet.view']);
    $this->getJson('/api/v1/sms/usage')->assertForbidden();
});

it('serves the receipt PDF of an approved payment only, still after a void', function () {
    [$b, $ag] = apvAgreement('AP15');
    fltActAs($b, APV_RECORDER);
    $pending = $this->postJson('/api/v1/rent-payments', apvBody($ag))->json('data.id');
    $this->get("/api/v1/rent-payments/{$pending}/receipt")->assertNotFound();

    fltActAs($b);
    $id = $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 1000]))->json('data.id');
    $res = $this->get("/api/v1/rent-payments/{$id}/receipt")->assertOk();
    expect($res->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(substr($res->getContent(), 0, 4))->toBe('%PDF')
        ->and($res->headers->get('Content-Disposition'))->toContain('receipt-RC-000001.pdf');

    $this->postJson("/api/v1/rent-payments/{$id}/void", ['reason' => 'Bounced'])->assertOk();
    $this->get("/api/v1/rent-payments/{$id}/receipt")->assertOk();

    fltActAs($b, ['fleet.view']);
    $this->get("/api/v1/rent-payments/{$id}/receipt")->assertForbidden();
});

it('gives each of two approvals of one agreement its own number', function () {
    [$b, $ag] = apvAgreement('AP16');
    $admin = fltActAs($b, APV_RECORDER);
    $ids = [
        $this->postJson('/api/v1/rent-payments', apvBody($ag))->json('data.id'),
        $this->postJson('/api/v1/rent-payments', apvBody($ag, ['amount' => 1000]))->json('data.id'),
    ];

    $numbers = BusinessContext::run($b, fn () => array_map(fn ($id) => RentPayments::approve($id, $admin)->receipt_no, $ids));
    expect($numbers)->toBe(['RC-000001', 'RC-000002']);
});
