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
        'settings' => DB::raw("settings - 'display_name' - 'default_wholesale_threshold' - 'logo_path' - 'sms_summary_frequency' - 'sms_summary_recipients'"),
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
        'business_type' => 'retail', 'store_name' => 'Main Store', 'shops' => ['Shop A'],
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

afterEach(function () {
    BusinessLogo::$gdProbe = null;
});

/** A PNG header only (signature + IHDR + IEND) declaring the given size: no pixel data. */
function bsPngHeader(int $width, int $height): string
{
    $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0)).$chunk('IEND', '');
}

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

    $this->putJson('/api/v1/business/settings', ['display_name' => 'Nope'])
        ->assertForbidden()
        ->assertJson(['code' => 'permission_denied', 'permission' => 'settings.manage']);
    expect(bsSettings())->not->toHaveKey('display_name');
});

// ── SMS summary (SMS Task 5) ─────────────────────────────────────────────────

it('saves the SMS summary frequency and recipients and returns them', function () {
    $admin = bsAdmin();
    $other = User::factory()->admin()->create(['business_id' => 1, 'phone' => '0712 555 '.random_int(100, 999)]);
    bsAs($admin);

    $this->putJson('/api/v1/business/settings', ['sms_summary_frequency' => 'weekly', 'sms_summary_recipients' => [$other->id]])
        ->assertOk()
        ->assertJsonPath('data.settings.sms_summary_frequency', 'weekly')
        ->assertJsonPath('data.settings.sms_summary_recipients', [$other->id]);

    // Turning it off keeps the recipients; recipients alone may change while it is on.
    $this->putJson('/api/v1/business/settings', ['sms_summary_frequency' => 'off'])->assertOk();
    expect(bsSettings())->toMatchArray(['sms_summary_frequency' => 'off', 'sms_summary_recipients' => [$other->id]]);

    $this->putJson('/api/v1/business/settings', ['sms_summary_frequency' => 'off', 'sms_summary_recipients' => []])->assertOk();
    expect(bsSettings()['sms_summary_recipients'])->toBe([]);
});

it('validates the SMS summary settings', function (Closure $body, string $errorKey) {
    bsAs(bsAdmin());

    $errors = $this->putJson('/api/v1/business/settings', $body())->assertStatus(422)->json('errors');

    expect(array_keys($errors))->toContain($errorKey);
})->with([
    'unknown frequency' => [fn () => ['sms_summary_frequency' => 'hourly'], 'sms_summary_frequency'],
    'on without recipients' => [fn () => ['sms_summary_frequency' => 'daily', 'sms_summary_recipients' => []], 'sms_summary_recipients'],
    'on, none stored' => [fn () => ['sms_summary_frequency' => 'daily'], 'sms_summary_recipients'],
    'a seller' => [fn () => ['sms_summary_frequency' => 'daily', 'sms_summary_recipients' => [
        User::factory()->seller()->create(['business_id' => 1, 'phone' => '0712 556 '.random_int(100, 999)])->id,
    ]], 'sms_summary_recipients'],
    'an admin without a phone' => [fn () => ['sms_summary_frequency' => 'daily', 'sms_summary_recipients' => [
        User::factory()->admin()->create(['business_id' => 1, 'phone' => null])->id,
    ]], 'sms_summary_recipients'],
    'an inactive admin' => [fn () => ['sms_summary_frequency' => 'daily', 'sms_summary_recipients' => [
        User::factory()->admin()->create(['business_id' => 1, 'phone' => '0712 557 '.random_int(100, 999), 'is_active' => false])->id,
    ]], 'sms_summary_recipients'],
    'another business admin' => [fn () => ['sms_summary_frequency' => 'daily', 'sms_summary_recipients' => [
        bsNewBusiness()[1]->id,
    ]], 'sms_summary_recipients'],
    'not a list of ids' => [fn () => ['sms_summary_recipients' => ['abc']], 'sms_summary_recipients.0'],
]);

it('refuses to clear the recipients while summaries are on', function () {
    $admin = User::factory()->admin()->create(['business_id' => 1, 'phone' => '0712 558 '.random_int(100, 999)]);
    bsAs($admin);
    $this->putJson('/api/v1/business/settings', ['sms_summary_frequency' => 'daily', 'sms_summary_recipients' => [$admin->id]])->assertOk();

    $this->putJson('/api/v1/business/settings', ['sms_summary_recipients' => []])
        ->assertStatus(422)->assertJsonValidationErrors('sms_summary_recipients');
    expect(bsSettings()['sms_summary_recipients'])->toBe([$admin->id]);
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
    expect($product())->toBe('12.000');

    $this->putJson('/api/v1/business/settings', ['default_wholesale_threshold' => 30])->assertOk();

    expect($product())->toBe('30.000')
        ->and($product(['wholesale_threshold' => null]))->toBe('30.000')
        ->and($product(['wholesale_threshold' => 5]))->toBe('5.000');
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
    // Fix round 1: allowlist.
    'use data: href' => ['<svg xmlns="http://www.w3.org/2000/svg"><use href="data:image/svg+xml;base64,PHN2Zz48L3N2Zz4="/></svg>'],
    'use xlink data: href' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><use xlink:href="data:image/png;base64,AAAA"/></svg>'],
    'style element' => ['<svg xmlns="http://www.w3.org/2000/svg"><style>@import url(https://x.example/a.css);</style><rect/></svg>'],
    'style attribute' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect style="background:url(https://x.example/a.png)"/></svg>'],
    'external url() fill' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect fill="url(https://x.example/a.svg#g)"/></svg>'],
    'html img' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:html="http://www.w3.org/1999/xhtml"><html:img src="https://x.example/a.png"/></svg>'],
    'image element' => ['<svg xmlns="http://www.w3.org/2000/svg"><image href="#a"/></svg>'],
    'a element' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="#a"><rect/></a></svg>'],
    'unknown attribute' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect formaction="x"/></svg>'],
    'foreign namespaced attribute' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:e="urn:evil"><rect e:x="1"/></svg>'],
    'no svg namespace' => ['<svg><rect/></svg>'],
]);

it('accepts a normal logo SVG with paths, gradients and text', function () {
    bsAs(bsAdmin());
    $svg = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" version="1.1" viewBox="0 0 200 60" width="200" height="60" preserveAspectRatio="xMidYMid meet">'
        .'<title>Zuri</title><desc>Logo</desc>'
        .'<defs>'
        .'<linearGradient id="lg" x1="0" y1="0" x2="1" y2="1" gradientUnits="objectBoundingBox"><stop offset="0" stop-color="#e91e63" stop-opacity="1"/><stop offset="1" stop-color="#9c27b0"/></linearGradient>'
        .'<radialGradient id="rg" cx="0.5" cy="0.5" r="0.5"><stop offset="0" stop-color="#fff"/></radialGradient>'
        .'<clipPath id="cp"><circle cx="30" cy="30" r="28"/></clipPath>'
        .'<symbol id="leaf" viewBox="0 0 10 10"><path d="M0 0 L10 10 Z" fill-rule="evenodd"/></symbol>'
        .'</defs>'
        .'<g transform="translate(2 2)" clip-path="url(#cp)" opacity="0.9">'
        .'<rect x="0" y="0" width="56" height="56" rx="8" ry="8" fill="url(#lg)" stroke="#333" stroke-width="1.5"/>'
        .'<ellipse cx="28" cy="28" rx="10" ry="6" fill="url(#rg)"/>'
        .'<polygon points="5,5 15,5 10,15" fill="#fff"/><polyline points="0,0 5,5" stroke="#000"/><line x1="0" y1="0" x2="5" y2="5" stroke="#000"/>'
        .'</g>'
        .'<use xlink:href="#leaf" x="60" y="10" width="10" height="10"/><use href="#leaf" x="75" y="10" width="10" height="10"/>'
        .'<text x="90" y="40" font-family="Arial, sans-serif" font-size="24" font-weight="bold" text-anchor="start" fill="#222">Zuri <tspan fill="#e91e63">Salon</tspan></text>'
        .'</svg>';

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->createWithContent('logo.svg', $svg)], ['Accept' => 'application/json'])
        ->assertOk();

    expect(Storage::disk('public')->get(bsSettings()['logo_path']))->toContain('Zuri <tspan');
});

it('refuses a raster declaring huge dimensions before decoding it', function (int $w, int $h) {
    bsAs(bsAdmin());
    $called = false;
    BusinessLogo::$gdProbe = function (string $fn) use (&$called) {
        $called = true;

        return function_exists($fn);
    };

    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->createWithContent('bomb.png', bsPngHeader($w, $h))], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'invalid_logo');

    expect($called)->toBeFalse() // never reached the GD resize
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'far too wide' => [100000, 10],
    'one px too wide' => [2049, 10],
    'one px too tall' => [10, 2049],
    'just over the pixel limit' => [2048, 1954], // 4,001,792
]);

it('accepts a raster at the decode limits', function (int $w, int $h) {
    expect(BusinessLogo::MAX_DECODE_SIDE)->toBe(2048)->and(BusinessLogo::MAX_DECODE_PIXELS)->toBe(4_000_000);
    bsAs(bsAdmin());
    // Header-only PNG at the limits: not refused as a bomb.
    $this->post('/api/v1/business/logo', ['logo' => UploadedFile::fake()->createWithContent('ok.png', bsPngHeader($w, $h))], ['Accept' => 'application/json'])
        ->assertOk();
})->with([
    'max side' => [2048, 10],
    'max side both ways under pixel limit' => [2048, 1953], // 3,999,744
    'exactly the pixel limit' => [2000, 2000], // 4,000,000
]);

it('only deletes this business own logo files', function () {
    [$other] = bsNewBusiness();
    $disk = Storage::disk('public');
    $disk->put('logos/'.$other->id.'-keepmeplease0000.png', 'x');
    $disk->put('elsewhere.txt', 'x');
    bsAs(bsAdmin());

    foreach (['logos/'.$other->id.'-keepmeplease0000.png', 'elsewhere.txt', 'logos/1-../elsewhere.txt'] as $foreign) {
        DB::update("UPDATE businesses SET settings = settings || jsonb_build_object('logo_path', ?::text) WHERE id = 1", [$foreign]);
        $this->deleteJson('/api/v1/business/logo')->assertOk();
    }

    expect($disk->exists('logos/'.$other->id.'-keepmeplease0000.png'))->toBeTrue()
        ->and($disk->exists('elsewhere.txt'))->toBeTrue();
});

it('deletes the new file when saving the path fails', function () {
    $ghost = new Business;
    $ghost->forceFill(['id' => 99999999, 'name' => 'Ghost', 'settings' => []]);
    $ghost->exists = true;

    expect(fn () => app(BusinessLogo::class)->store($ghost, UploadedFile::fake()->image('logo.png', 10, 10)))
        ->toThrow(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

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

it('shows the logo_url in the platform business detail and list', function () {
    [$business] = bsNewBusiness();
    bsAs(User::factory()->superAdmin()->create());

    $this->getJson("/api/v1/platform/businesses/{$business->id}")->assertOk()->assertJsonPath('data.logo_url', null);

    $url = $this->post("/api/v1/platform/businesses/{$business->id}/logo", ['logo' => UploadedFile::fake()->image('logo.png', 32, 32)], ['Accept' => 'application/json'])
        ->assertOk()->json('data.logo_url');
    expect($url)->toBe(Storage::disk('public')->url(bsSettings($business->id)['logo_path']));

    $this->getJson("/api/v1/platform/businesses/{$business->id}")->assertOk()->assertJsonPath('data.logo_url', $url);
    $row = collect($this->getJson('/api/v1/platform/businesses')->assertOk()->json('data'))->firstWhere('id', $business->id);
    expect($row['logo_url'])->toBe($url);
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

it('returns the stored SMS summary settings in the /auth/me business block', function () {
    $admin = bsAdmin();
    bsAs($admin);

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.business.sms_summary', ['frequency' => 'off', 'recipients' => []]);

    DB::table('businesses')->where('id', 1)->update([
        'settings' => DB::raw("settings || '{\"sms_summary_frequency\":\"weekly\",\"sms_summary_recipients\":[".$admin->id."]}'::jsonb"),
    ]);

    $this->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.business.sms_summary', ['frequency' => 'weekly', 'recipients' => [$admin->id]]);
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

it('renders the PDF name-only when GD cannot handle the stored PNG', function () {
    [$business] = bsNewBusiness('No GD Biz');
    app(BusinessLogo::class)->store($business, UploadedFile::fake()->image('logo.png', 40, 20));
    BusinessLogo::$gdProbe = fn (string $fn) => false;

    $data = BusinessContext::run($business, fn () => app(ReportService::class)->gatherData(now()->toDateString(), now()->toDateString(), 'monthly'));

    expect($data['brandLogo'])->toBeNull()
        ->and(app(ReportService::class)->pdf('reports.monthly', $data)->output())->toStartWith('%PDF');

    // JPEG needs no GD: still embedded.
    app(BusinessLogo::class)->store($business, UploadedFile::fake()->image('logo.jpg', 40, 20));
    $data = BusinessContext::run($business, fn () => app(ReportService::class)->gatherData(now()->toDateString(), now()->toDateString(), 'monthly'));
    expect($data['brandLogo'])->toStartWith('data:image/jpeg;base64,');
});

it('renders the PDF name-only when embedding the logo fails', function () {
    $data = app(ReportService::class)->gatherData(now()->toDateString(), now()->toDateString(), 'weekly');
    // Stands in for any logo failure during rendering (e.g. dompdf without GD throwing on a PNG).
    $data['brandLogo'] = new class
    {
        public function __toString(): string
        {
            throw new RuntimeException('logo failed');
        }
    };

    $pdf = app(ReportService::class)->pdf('reports.weekly', $data);
    expect($pdf->output())->toStartWith('%PDF');

    // Without a logo, a rendering failure is not swallowed.
    $data['brandLogo'] = null;
    $data['salesByLocation'] = 'not a collection';
    expect(fn () => app(ReportService::class)->pdf('reports.weekly', $data))->toThrow(\ErrorException::class);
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
