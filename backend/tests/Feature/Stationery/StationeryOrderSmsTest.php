<?php

use App\Models\User;
use App\Services\Sms\BeemClient;
use App\Services\Sms\BeemResult;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/* Stationery Phase 3, P3-1: order ready and debt reminder SMS (spec 2026-12-24-stationery-phase3-design.md). */

require_once __DIR__.'/stationery_helpers.php';

/** A fake Beem that accepts every message and keeps the texts. */
function osBeem(): ArrayObject
{
    $sent = new ArrayObject;
    app()->instance(BeemClient::class, new class($sent) extends BeemClient
    {
        public function __construct(private ArrayObject $sent) {}

        public function isConfigured(): bool
        {
            return true;
        }

        public function send(string $text, array $recipients): BeemResult
        {
            foreach ($recipients as $r) {
                $this->sent->append(['text' => $text, 'phone' => $r['phone']]);
            }

            return new BeemResult(true, 'req', acceptedIds: array_column($recipients, 'id'));
        }
    });

    return $sent;
}

/** A stationery shop with Customers, a pen at 500 and a client: [business, admin, shop, pen, client]. */
function osSetup(?string $phone = '0754111222'): array
{
    [$b, $admin, $shop] = svBusiness();
    DB::table('businesses')->where('id', $b->id)->update(['modules' => json_encode(['customers'])]);
    Entitlements::forget($b->fresh());
    stHeaders($admin);
    $pen = svStocked($admin, $shop, 'Pen', 100, 300, 500);
    $client = test()->postJson('/api/v1/clients', ['name' => 'Mwanza Secondary', 'phone' => $phone, 'location_id' => $shop])->assertCreated()->json('data.id');

    return [$b, $admin, $shop, $pen, $client];
}

/** An order of 10 pens (5,000), confirmed, with $paid paid, then completed. */
function osCompleted(int $client, int $pen, int $paid = 2000, ?string $due = null): int
{
    $id = test()->postJson('/api/v1/orders', ['client_id' => $client, 'due_date' => $due, 'items' => [['product_id' => $pen, 'quantity' => 10]]])->json('data.id');
    test()->postJson("/api/v1/orders/{$id}/confirm")->assertOk();
    if ($paid > 0) {
        test()->postJson("/api/v1/orders/{$id}/payments", ['amount' => $paid, 'payment_method' => 'cash'])->assertCreated();
    }
    test()->postJson("/api/v1/orders/{$id}/complete")->assertOk();

    return $id;
}

it('sends one ready SMS when an order is completed, with the balance', function () {
    $sent = osBeem();
    [, , , $pen, $client] = osSetup();
    $id = osCompleted($client, $pen);

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['phone'])->toBe('255754111222')
        ->and($sent[0]['text'])->toContain("order #{$id} is ready for collection at Shop")->toContain('Balance to pay: TZS 3,000.');
    $this->getJson("/api/v1/orders/{$id}")->assertOk()->assertJsonPath('data.ready_sms_error', null)
        ->assertJsonPath('data.sms.0.kind', 'order_ready')->assertJsonPath('data.sms.0.status', 'sent');

    // Paid in full says so.
    $paid = osCompleted($client, $pen, 5000);
    expect($sent[1]['text'])->toContain("order #{$paid} is ready")->toContain('Paid in full.');
});

it('completes the order even when the ready SMS cannot go, and says why; the setting turns it off', function () {
    $sent = osBeem();
    [, , , $pen, $client] = osSetup(null);
    $id = osCompleted($client, $pen);
    $this->getJson("/api/v1/orders/{$id}")->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.ready_sms_error', 'The customer has no valid phone number.');
    expect($sent)->toHaveCount(0);

    [, , , $pen2, $client2] = osSetup();
    $this->putJson('/api/v1/business/settings', ['order_ready_sms' => false])->assertOk();
    osCompleted($client2, $pen2);
    expect($sent)->toHaveCount(0);
});

it('sends automatic reminders from the deadline, every 7 days, at most 3, and none once paid', function () {
    $sent = osBeem();
    [$b, , , $pen, $client] = osSetup();
    $due = today()->addDays(2)->toDateString();
    $id = osCompleted($client, $pen, 2000, $due);
    $sent->exchangeArray([]);
    $run = fn (string $date) => $this->artisan('orders:send-debt-reminders', ['--date' => $date])->assertSuccessful();

    $run(today()->addDay()->toDateString());                        // before the deadline: nothing
    expect($sent)->toHaveCount(0);
    $run($due);                                                     // deadline: 1st
    $run($due);                                                     // same day again: nothing more
    expect($sent)->toHaveCount(1)->and($sent[0]['text'])->toContain("TZS 3,000 is due on order #{$id}");
    $run(today()->addDays(6)->toDateString());                      // 4 days later: not yet
    $run(today()->addDays(9)->toDateString());                      // 7 days later: 2nd
    $run(today()->addDays(16)->toDateString());                     // 3rd
    $run(today()->addDays(23)->toDateString());                     // the cap: no 4th
    expect($sent)->toHaveCount(3);

    // Paid: no more reminders, even by hand.
    $this->postJson("/api/v1/orders/{$id}/payments", ['amount' => 3000, 'payment_method' => 'cash'])->assertCreated();
    $this->postJson("/api/v1/orders/{$id}/remind")->assertUnprocessable()->assertJsonValidationErrors('sms');
    expect(BusinessContext::run($b, fn () => DB::table('sms_messages')->where('customer_order_id', $id)->where('kind', 'debt_reminder')->count()))->toBe(3);
});

it('lets the owner send a reminder by hand, once a day, and keeps the button from a seller', function () {
    $sent = osBeem();
    [$b, $admin, $shop, $pen, $client] = osSetup();
    $id = osCompleted($client, $pen);
    $sent->exchangeArray([]);

    $seller = User::factory()->seller()->create(['business_id' => $b->id, 'location_id' => $shop]);
    $this->postJson("/api/v1/orders/{$id}/remind", [], stHeaders($seller))->assertForbidden();
    stHeaders($admin);
    $this->postJson("/api/v1/orders/{$id}/remind")->assertOk()->assertJsonPath('data.sms.1.kind', 'debt_reminder')
        ->assertJsonPath('data.sms.1.automatic', false);
    $this->postJson("/api/v1/orders/{$id}/remind")->assertUnprocessable()->assertJsonPath('errors.sms.0', 'A reminder was already sent for this order today.');
    expect($sent)->toHaveCount(1);

    // The debt report lists the order ids for the button.
    $this->getJson('/api/v1/reports/orders')->assertOk()->assertJsonPath('data.debt.0.order_ids', [$id]);
});

it('sends no automatic reminders when the setting is off, and keeps the settings to stationery', function () {
    $sent = osBeem();
    [, , , $pen, $client] = osSetup();
    osCompleted($client, $pen, 2000, today()->toDateString());
    $sent->exchangeArray([]);
    $this->putJson('/api/v1/business/settings', ['debt_reminder_sms' => false])->assertOk();
    $this->artisan('orders:send-debt-reminders')->assertSuccessful();
    expect($sent)->toHaveCount(0);

    stHeaders(User::factory()->admin()->create(['business_id' => 1]));
    $this->putJson('/api/v1/business/settings', ['order_ready_sms' => false])->assertUnprocessable()->assertJsonValidationErrors('order_ready_sms');
});

it('lets the database refuse a second live reminder with the same key (two requests at once)', function () {
    osBeem();
    [$b, , , $pen, $client] = osSetup();
    $id = osCompleted($client, $pen);
    $this->postJson("/api/v1/orders/{$id}/remind")->assertOk();
    $row = BusinessContext::run($b, fn () => DB::table('sms_messages')->where('customer_order_id', $id)->where('kind', 'debt_reminder')->first());

    expect(fn () => BusinessContext::run($b, fn () => DB::table('sms_messages')->insert([
        'kind' => 'debt_reminder', 'phone' => $row->phone, 'message' => 'x', 'segments' => 1, 'status' => 'pending', 'attempts' => 0,
        'period_key' => $row->period_key, 'customer_order_id' => $id, 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(UniqueConstraintViolationException::class);
});
