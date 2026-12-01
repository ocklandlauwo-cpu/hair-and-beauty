<?php

use App\Mail\MonthlyReportMail;
use App\Mail\WeeklyReportMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/** Scheduled reports go only to businesses with excel_pdf_reports (Professional). */
function reportPlanId(): int
{
    return \App\Models\Plan::where('code', 'professional')->value('id');
}

it('send-weekly command dispatches mail to all active admins', function () {
    Mail::fake();

    User::factory()->admin()->create(['email' => 'admin1@test.com', 'is_active' => true]);
    User::factory()->admin()->create(['email' => 'admin2@test.com', 'is_active' => true]);
    User::factory()->admin()->create(['email' => 'inactive@test.com', 'is_active' => false]);

    $this->artisan('reports:send-weekly')->assertSuccessful();

    Mail::assertSent(WeeklyReportMail::class, 2); // only the 2 active admins
});

it('send-monthly command dispatches mail to all active admins', function () {
    Mail::fake();

    User::factory()->admin()->create(['email' => 'madmin@test.com', 'is_active' => true]);

    $this->artisan('reports:send-monthly')->assertSuccessful();

    Mail::assertSent(MonthlyReportMail::class, 1);
});

it('send-weekly --dry-run does not send mail', function () {
    Mail::fake();
    User::factory()->admin()->create();

    $this->artisan('reports:send-weekly --dry-run')->assertSuccessful();

    Mail::assertNothingSent();
});

it('send-weekly runs per business and mails only that business admins', function () {
    Mail::fake();

    $b = \App\Models\Business::create(['name' => 'Biz B', 'slug' => 'biz-b-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail', 'plan_id' => reportPlanId()]);
    $a1 = User::factory()->admin()->create(['email' => 'a1-'.uniqid().'@test.com', 'is_active' => true]);
    $bAdmin = User::factory()->admin()->create(['email' => 'b-'.uniqid().'@test.com', 'is_active' => true, 'business_id' => $b->id]);

    $this->artisan('reports:send-weekly')
        ->expectsOutputToContain('Biz B: weekly report sent to 1 admin(s).')
        ->assertSuccessful();

    $b1Ids = User::withoutGlobalScopes()->where('business_id', 1)->where('role', 'admin')->where('is_active', true)->pluck('email');

    // Every business-1 admin got exactly one mail; the B admin got exactly one.
    foreach ($b1Ids as $email) {
        Mail::assertSent(WeeklyReportMail::class, fn ($m) => $m->hasTo($email), 1);
    }
    Mail::assertSent(WeeklyReportMail::class, fn ($m) => $m->hasTo($bAdmin->email) && $m->adminName === $bAdmin->name, 1);
    Mail::assertSent(WeeklyReportMail::class, $b1Ids->count() + 1);
    expect(\App\Support\BusinessContext::id())->toBe(1);
});

it('send-monthly --dry-run names each business', function () {
    Mail::fake();
    $b = \App\Models\Business::create(['name' => 'Biz C', 'slug' => 'biz-c-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail', 'plan_id' => reportPlanId()]);

    $this->artisan('reports:send-monthly --dry-run')
        ->expectsOutputToContain('Biz C: would send monthly report')
        ->assertSuccessful();

    Mail::assertNothingSent();
});

it('send-weekly continues to other businesses when one fails and exits with failure', function () {
    Mail::fake();

    $b = \App\Models\Business::create(['name' => 'Biz Fail', 'slug' => 'biz-f-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail', 'plan_id' => reportPlanId()]);
    $bAdmin = User::factory()->admin()->create(['email' => 'f-'.uniqid().'@test.com', 'is_active' => true, 'business_id' => $b->id]);

    $real = app(\App\Services\ReportService::class);
    $this->app->instance(\App\Services\ReportService::class, new class($real, $b->id) extends \App\Services\ReportService {
        public function __construct(private $real, private int $failId) {}

        public function gatherData(...$args): array
        {
            if (\App\Support\BusinessContext::id() === $this->failId) {
                throw new \RuntimeException('boom');
            }

            return $this->real->gatherData(...$args);
        }
    });

    $this->artisan('reports:send-weekly')
        ->expectsOutputToContain('Biz Fail: failed - boom')
        ->assertFailed();

    Mail::assertNotSent(WeeklyReportMail::class, fn ($m) => $m->hasTo($bAdmin->email));
    $b1 = User::withoutGlobalScopes()->where('business_id', 1)->where('role', 'admin')->where('is_active', true)->count();
    Mail::assertSent(WeeklyReportMail::class, $b1);
    expect(\App\Support\BusinessContext::id())->toBe(1);
});

it('send-monthly runs per business and mails only that business admins', function () {
    Mail::fake();

    $b = \App\Models\Business::create(['name' => 'Biz M', 'slug' => 'biz-m-'.uniqid(), 'owner_name' => 'Test Owner', 'industry' => 'retail', 'plan_id' => reportPlanId()]);
    $bAdmin = User::factory()->admin()->create(['email' => 'm-'.uniqid().'@test.com', 'is_active' => true, 'business_id' => $b->id]);

    $this->artisan('reports:send-monthly')
        ->expectsOutputToContain('Biz M: monthly report sent to 1 admin(s).')
        ->assertSuccessful();

    Mail::assertSent(MonthlyReportMail::class, fn ($m) => $m->hasTo($bAdmin->email), 1);
    $b1 = User::withoutGlobalScopes()->where('business_id', 1)->where('role', 'admin')->where('is_active', true)->count();
    Mail::assertSent(MonthlyReportMail::class, $b1 + 1);
});
