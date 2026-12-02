<?php

use App\Mail\MonthlyReportMail;
use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use App\Services\BusinessLogo;
use App\Services\Platform\CreateBusiness;
use App\Services\ReportService;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/*
 * Project 4, Task 6: business settings (display name, default wholesale threshold), the logo
 * (business admin and Super Admin), report branding and /auth/me.
 */

function bsPin(): void
{
    DB::table('businesses')->where('id', 1)->update([
        'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'),
        'modules' => json_encode(Business::MODULES),
        'trial_ends_at' => now()->addDays(30)->toDateString(),
        'settings' => DB::raw("settings - 'display_name' - 'default_wholesale_threshold' - 'logo_path'"),
    ]);
}

function bsAs(User $user): void
{
    app('auth')->forgetGuards();
    Permissions::forget();
    Sanctum::actingAs($user);
}

function bsAdmin(): User
{
    return User::factory()->admin()->create(['business_id' => 1]);
}

/** A business made by the wizard and its first admin. */
function bsNewBusiness(string $name = 'Other Biz'): array
{
    $u = uniqid();
    $business = app(CreateBusiness::class)->handle([
        'name' => "{$name} {$u}", 'industry' => 'retail', 'contact_phone' => '0754 000 333', 'owner_name' => 'Owner',
        'plan_id' => Plan::where('code', 'professional')->value('id'), 'start' => 'trial',
        'admin' => ['name' => 'BS Admin', 'email' => "bs-admin-{$u}@example.com", 'password' => 'secret-pass-1'],
        'store_name' => 'Main Store', 'shops' => ['Shop A'],
    ], null);

    return [$business, User::withoutGlobalScopes()->where('business_id', $business->id)->sole()];
}

function bsSettings(int $id = 1): array
{
    return Business::findOrFail($id)->settings ?? [];
}

beforeEach(function () {
    Storage::fake('public');
    bsPin();
});

// ── Settings ───────────────────────────────────────────────────────────────

it('updates only the keys sent and keeps the others', function () {
    DB::table('businesses')->where('id', 1)->update(['settings' => DB::raw("settings || '{\"other_key\": 5, \"direct_purchase_roles\": [\"admin\", \"seller\"]}'::jsonb")]);
    bsAs(bsAdmin());

    $this->putJson('/api/v1/business/settings', ['default_wholesale_threshold' => 24])
        ->assertOk()
        ->assertJsonPath('data.business.default_wholesale_threshold', 24)
        ->assertJsonPath('data.business.display_name', null)
        ->assertJsonPath('data.settings.default_wholesale_threshold', 24);

    $this->putJson('/api/v1/business/settings', ['display_name' => '  Mama Shop  '])
        ->assertOk()
        ->assertJsonPath('data.business.display_name', 'Mama Shop');

    expect(bsSettings())->toMatchArray([
        'other_key' => 5,
        'direct_purchase_roles' => ['admin', 'seller'],
        'default_wholesale_threshold' => 24,
        'display_name' => 'Mama Shop',
    ]);

    // Empty display name clears it (falls back to the legal name).
    $this->putJson('/api/v1/business/settings', ['display_name' => ''])->assertOk()->assertJsonPath('data.business.display_name', null);
    expect(bsSettings()['display_name'])->toBeNull()
        ->and(Business::find(1)->displayName())->toBe(Business::find(1)->name)
        ->and(bsSettings()['default_wholesale_threshold'])->toBe(24);

    // The existing key still works on its own.
    $this->putJson('/api/v1/business/settings', ['direct_purchase_roles' => ['admin']])->assertOk();
    expect(bsSettings()['direct_purchase_roles'])->toBe(['admin'])
        ->and(bsSettings()['default_wholesale_threshold'])->toBe(24);
});

it('validates the settings', function (array $body, string $errorKey) {
    bsAs(bsAdmin());

    $errors = $this->putJson('/api/v1/business/settings', $body)->assertStatus(422)->json('errors');

    expect(array_keys($errors))->toContain($errorKey);
})->with([
    'nothing sent' => [[], 'settings'],
    'display name too long' => [['display_name' => str_repeat('a', 101)], 'display_name'],
    'display name not a string' => [['display_name' => ['x']], 'display_name'],
    'threshold zero' => [['default_wholesale_threshold' => 0], 'default_wholesale_threshold'],
    'threshold too big' => [['default_wholesale_threshold' => 10001], 'default_wholesale_threshold'],
    'threshold not an integer' => [['default_wholesale_threshold' => 'abc'], 'default_wholesale_threshold'],
    'threshold decimal' => [['default_wholesale_threshold' => 2.5], 'default_wholesale_threshold'],
    'threshold null' => [['default_wholesale_threshold' => null], 'default_wholesale_threshold'],
    'roles null' => [['direct_purchase_roles' => null, 'display_name' => 'X'], 'direct_purchase_roles'],
]);

it('accepts the threshold bounds and a 100-character name', function () {
    bsAs(bsAdmin());

    $this->putJson('/api/v1/business/settings', ['default_wholesale_threshold' => 1, 'display_name' => str_repeat('a', 100)])->assertOk();
    $this->putJson('/api/v1/business/settings', ['default_wholesale_threshold' => 10000])->assertOk();

    expect(bsSettings()['default_wholesale_threshold'])->toBe(10000);
});

it('refuses settings without settings.manage', function () {
    bsAs(User::factory()->storeKeeper()->create(['business_id' => 1]));

    $this->putJson('/api/v1/business/settings', ['display_name' => 'Nope'])->assertForbidden();
    expect(bsSettings())->not->toHaveKey('display_name');
});

// ── Product default threshold ──────────────────────────────────────────────

it('gives a new product the business default threshold unless one is sent', function () {
    $admin = bsAdmin();
    bsAs($admin);
    $category = BusinessContext::run(1, fn () => DB::table('categories')->insertGetId([
        'name' => 'BS Cat '.uniqid(), 'created_at' => now(), 'updated_at' => now(),
    ]));
    $product = fn (array $extra = []) => $this->postJson('/api/v1/products', [
        'category_id' => $category, 'name' => 'BS Product '.uniqid(), 'wholesale_price' => 100, 'retail_price' => 150,
    ] + $extra)->assertCreated()->json('data.wholesale_threshold');

    // No setting: 12.
    expect($product())->toBe(12);

    $this->putJson('/api/v1/business/settings', ['default_wholesale_threshold' => 30])->assertOk();

    expect($product())->toBe(30)
        ->and($product(['wholesale_threshold' => null]))->toBe(30)
        ->and($product(['wholesale_threshold' => 5]))->toBe(5);
});

// ── Logo ───────────────────────────────────────────────────────────────────

function bsCleanSvg(): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="40" height="40">'
        .'<defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs>'
        .'<rect width="40" height="40" fill="url(#g)"/><use xlink:href="#g"/></svg>';
}

it('uploads a PNG logo, replaces it and removes it, deleting old files', function () {
    bsAs(bsAdmin());
    $disk = Storage::disk('public');

    $first = $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->image('logo.png', 200, 100)], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['name', 'display_name', 'logo_url', 'default_wholesale_threshold']])
        ->json('data.logo_url');

    $path1 = bsSettings()['logo_path'];
    expect($path1)->toMatch('/^logos\/1-[A-Za-z0-9]{16}\.png$/')
        ->and($disk->exists($path1))->toBeTrue()
        ->and($first)->toBe($disk->url($path1));

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->image('logo2.jpg', 100, 100)], ['Accept' => 'application/json'])->assertOk();
    $path2 = bsSettings()['logo_path'];

    expect($path2)->toEndWith('.jpg')->not->toBe($path1)
        ->and($disk->exists($path2))->toBeTrue()
        ->and($disk->exists($path1))->toBeFalse();

    $this->deleteJson('/api/v1/business/logo')->assertOk()->assertJsonPath('data.logo_url', null);

    expect(bsSettings())->not->toHaveKey('logo_path')
        ->and($disk->exists($path2))->toBeFalse()
        ->and($disk->allFiles('logos'))->toBe([]);

    // Removing again is a no-op.
    $this->deleteJson('/api/v1/business/logo')->assertOk();
});

it('scales a large raster logo down to fit 512 px', function () {
    bsAs(bsAdmin());

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->image('big.png', 1200, 600)], ['Accept' => 'application/json'])->assertOk();

    $size = getimagesizefromstring(Storage::disk('public')->get(bsSettings()['logo_path']));
    expect([$size[0], $size[1]])->toBe(BusinessLogo::canResize() ? [512, 256] : [1200, 600]);
})->skip(fn () => ! function_exists('imagecreatetruecolor'), 'GD is needed to make the fake image');

it('rejects a wrong type and an oversize file', function () {
    bsAs(bsAdmin());

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('logo');
    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->create('logo.gif', 10, 'image/gif')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('logo');
    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->image('big.png')->size(1025)], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('logo');
    $this->postJson('/api/v1/business/logo', [])->assertStatus(422)->assertJsonValidationErrors('logo');

    // A file claiming to be a PNG that is not an image.
    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->createWithContent('fake.png', 'not an image')], ['Accept' => 'application/json'])
        ->assertStatus(422);

    expect(bsSettings())->not->toHaveKey('logo_path')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

it('stores a clean SVG re-serialised', function () {
    bsAs(bsAdmin());

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<?xml version="1.0"?>'."\n".bsCleanSvg())], ['Accept' => 'application/json'])
        ->assertOk();

    $path = bsSettings()['logo_path'];
    expect($path)->toEndWith('.svg');
    $stored = Storage::disk('public')->get($path);
    expect($stored)->toStartWith('<svg')->toContain('xlink:href="#g"');
});

it('refuses a malicious SVG with invalid_logo and stores nothing', function (string $svg) {
    bsAs(bsAdmin());

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.svg', $svg)], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_logo');

    expect(bsSettings())->not->toHaveKey('logo_path')
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'script' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'namespaced script' => ['<s:svg xmlns:s="http://www.w3.org/2000/svg"><s:script>alert(1)</s:script></s:svg>'],
    'onload' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect/></svg>'],
    'onclick upper case' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect ONCLICK="alert(1)"/></svg>'],
    'foreignObject' => ['<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><div xmlns="http://www.w3.org/1999/xhtml">x</div></foreignObject></svg>'],
    'external xlink:href' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="https://evil.example/x.png"/></svg>'],
    'external href' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="https://evil.example"><rect/></a></svg>'],
    'javascript href' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="javascript:alert(1)"><rect/></a></svg>'],
    'encoded javascript href' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="&#106;avascript:alert(1)"><rect/></a></svg>'],
    'javascript with whitespace' => ["<svg xmlns=\"http://www.w3.org/2000/svg\"><a href=\"java\tscript:alert(1)\"><rect/></a></svg>"],
    'animate href' => ['<svg xmlns="http://www.w3.org/2000/svg"><a><animate attributeName="href" values="#a"/><rect/></a></svg>'],
    'doctype' => ['<!DOCTYPE svg [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>'],
    'external entity' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&xxe;</text></svg>'],
    'stylesheet PI' => ['<?xml-stylesheet href="https://evil.example/x.css"?><svg xmlns="http://www.w3.org/2000/svg"><rect/></svg>'],
    'not an svg root' => ['<html xmlns="http://www.w3.org/1999/xhtml"><body>x</body></html>'],
    'not xml' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>'],
]);

it('refuses logo changes without settings.manage', function () {
    bsAs(User::factory()->storeKeeper()->create(['business_id' => 1]));

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->image('logo.png', 50, 50)], ['Accept' => 'application/json'])
        ->assertForbidden()
        ->assertJson(['code' => 'permission_denied', 'permission' => 'settings.manage']);
    $this->deleteJson('/api/v1/business/logo')
        ->assertForbidden()
        ->assertJsonPath('code', 'permission_denied');

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('lets the Super Admin upload and remove another business logo', function () {
    [$business] = bsNewBusiness();
    $disk = Storage::disk('public');
    bsAs(User::factory()->superAdmin()->create());

    $url = $this->post("/api/v1/platform/businesses/{$business->id}/logo", ['logo' => UploadedFile::fake()->image('logo.webp', 64, 64)], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.logo_url');

    $path = bsSettings($business->id)['logo_path'];
    expect($path)->toMatch('/^logos\/'.$business->id.'-[A-Za-z0-9]{16}\.webp$/')
        ->and($disk->exists($path))->toBeTrue()
        ->and($url)->toBe($disk->url($path))
        ->and(bsSettings())->not->toHaveKey('logo_path')
        ->and(BusinessContext::id())->toBe(1);

    $this->post("/api/v1/platform/businesses/{$business->id}/logo", ['logo' => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="x()"/>')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('code', 'invalid_logo');
    expect(bsSettings($business->id)['logo_path'])->toBe($path);

    $this->deleteJson("/api/v1/platform/businesses/{$business->id}/logo")->assertOk()->assertJsonPath('data.logo_url', null);
    expect($disk->exists($path))->toBeFalse()
        ->and(bsSettings($business->id))->not->toHaveKey('logo_path');

    $this->post('/api/v1/platform/businesses/999999/logo', ['logo' => UploadedFile::fake()->image('logo.png', 10, 10)], ['Accept' => 'application/json'])
        ->assertNotFound();
});

it('refuses the platform logo routes to business users', function () {
    bsAs(bsAdmin());

    $this->post('/api/v1/platform/businesses/1/logo', ['logo' => UploadedFile::fake()->image('logo.png', 10, 10)], ['Accept' => 'application/json'])
        ->assertForbidden();
    $this->deleteJson('/api/v1/platform/businesses/1/logo')->assertForbidden();
});

// ── /auth/me ───────────────────────────────────────────────────────────────

it('returns display_name and logo_url in the /auth/me business block', function () {
    $admin = bsAdmin();
    bsAs($admin);

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.business.display_name', Business::find(1)->name)
        ->assertJsonPath('data.business.logo_url', null)
        ->assertJsonPath('data.business.default_wholesale_threshold', 12);

    $this->putJson('/api/v1/business/settings', ['display_name' => 'Kidigit Beauty', 'default_wholesale_threshold' => 6])->assertOk();
    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->image('logo.png', 10, 10)], ['Accept' => 'application/json'])->assertOk();

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.business.name', Business::find(1)->name)
        ->assertJsonPath('data.business.display_name', 'Kidigit Beauty')
        ->assertJsonPath('data.business.logo_url', Storage::disk('public')->url(bsSettings()['logo_path']))
        ->assertJsonPath('data.business.default_wholesale_threshold', 6);
});

// ── Reports ────────────────────────────────────────────────────────────────

it('brands the PDF and email report views with the business display name and logo', function () {
    [$business] = bsNewBusiness('Branded Biz');
    DB::update("UPDATE businesses SET settings = settings || '{\"display_name\": \"Zuri Salon\"}'::jsonb WHERE id = ?", [$business->id]);
    $business->refresh();
    $png = UploadedFile::fake()->image('logo.png', 40, 20);
    app(BusinessLogo::class)->store($business, $png);

    $from = now()->startOfMonth()->toDateString();
    $to = now()->endOfMonth()->toDateString();
    $data = BusinessContext::run($business, fn () => app(ReportService::class)->gatherData($from, $to, 'monthly'));

    expect($data['brandName'])->toBe('Zuri Salon')
        ->and($data['brandLogo'])->toStartWith('data:image/png;base64,');

    foreach (['reports.monthly', 'reports.weekly'] as $view) {
        $html = view($view, $data)->render();
        expect($html)->toContain('Zuri Salon')
            ->toContain('src="data:image/png;base64,')
            ->not->toContain('Hair & Beauty')
            ->not->toContain('Hair &amp; Beauty');
    }

    // dompdf renders it with the embedded logo.
    expect(Pdf::loadView('reports.monthly', $data)->output())->toStartWith('%PDF');

    $mail = (new MonthlyReportMail('Admin', $from, $to, 'pdf', 'r.pdf', 'Zuri Salon', $business->logoUrl()))->render();
    expect($mail)->toContain('Zuri Salon')
        ->toContain(e($business->logoUrl()))
        ->not->toContain('Hair & Beauty')
        ->not->toContain('Hair &amp; Beauty');
});

it('falls back to the business name and shows no logo for an SVG in PDFs', function () {
    [$business] = bsNewBusiness('Plain Biz');
    app(BusinessLogo::class)->store($business, UploadedFile::fake()->createWithContent('logo.svg', bsCleanSvg()));

    $data = BusinessContext::run($business, fn () => app(ReportService::class)->gatherData(now()->toDateString(), now()->toDateString(), 'weekly'));

    expect($data['brandName'])->toBe($business->name)
        ->and($data['brandLogo'])->toBeNull();

    $html = view('reports.weekly', $data)->render();
    expect($html)->toContain(e($business->name))->not->toContain('<img');
});
