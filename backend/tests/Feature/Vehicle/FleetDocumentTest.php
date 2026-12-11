<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\FleetDocument;
use App\Models\Guarantor;
use App\Models\Plan;
use App\Services\Fleet\FleetDocuments;
use App\Support\BusinessContext;
use App\Support\BusinessDefaults;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/* Vehicle V1, Task 9: private fleet documents. */

require_once __DIR__.'/fleet_helpers.php';

const FDOC_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

/** A real temporary file (so the MIME is detected from its content), reported by the client as $name / $clientMime. */
function fdocFile(string $name, string $contents, string $clientMime = 'application/octet-stream'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'fdoc');
    file_put_contents($path, $contents);
    register_shutdown_function(fn () => @unlink($path));

    return new UploadedFile($path, $name, $clientMime, null, true);
}

function fdocPng(string $name = 'front.png', string $clientMime = 'image/png'): UploadedFile
{
    return fdocFile($name, base64_decode(FDOC_PNG), $clientMime);
}

function fdocPdf(string $name = 'card.pdf'): UploadedFile
{
    return fdocFile($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n", 'application/pdf');
}

function fdocDriver(Business $b, string $phone = '255758000001'): Driver
{
    return BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Juma', 'phone' => $phone, 'status' => 'active']));
}

/** A document row (and file on the faked disk) created directly. */
function fdocRow(Business $b, string $ownerType, int $ownerId, string $kind = 'other'): FleetDocument
{
    $path = $b->id.'/'.uniqid('', true).'.pdf';
    Storage::disk('fleet_docs')->put($path, '%PDF-1.4');

    return BusinessContext::run($b, fn () => FleetDocument::create([
        'owner_type' => $ownerType, 'owner_id' => $ownerId, 'kind' => $kind, 'original_name' => 'x.pdf',
        'mime' => 'application/pdf', 'size_bytes' => 8, 'path' => $path,
    ]));
}

beforeEach(fn () => Storage::fake('fleet_docs'));

it('uploads, lists, downloads and deletes a vehicle document', function () {
    $b = fltBusiness();
    $user = fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC1');

    $res = $this->post('/api/v1/fleet-documents', ['owner_type' => 'vehicle', 'owner_id' => $v->id, 'kind' => 'photo', 'file' => fdocPng()], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonPath('data.kind', 'photo')->assertJsonPath('data.original_name', 'front.png')->assertJsonPath('data.mime', 'image/png');
    $id = $res->json('data.id');
    expect(array_keys($res->json('data')))->toEqualCanonicalizing(['id', 'kind', 'original_name', 'mime', 'size_bytes', 'created_at']);

    $doc = BusinessContext::run($b, fn () => FleetDocument::findOrFail($id));
    expect($doc->path)->toMatch('#^'.$b->id.'/[0-9a-f-]{36}\.png$#')
        ->and($doc->uploaded_by)->toBe($user->id)
        ->and($doc->size_bytes)->toBe(strlen(base64_decode(FDOC_PNG)));
    Storage::disk('fleet_docs')->assertExists($doc->path);

    $this->getJson("/api/v1/fleet-documents?owner_type=vehicle&owner_id={$v->id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

    $file = $this->get("/api/v1/fleet-documents/{$id}/file")->assertOk();
    expect($file->headers->get('Content-Type'))->toBe('image/png')
        ->and($file->headers->get('Content-Disposition'))->toBe('inline; filename=front.png')
        ->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($file->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($file->streamedContent())->toBe(base64_decode(FDOC_PNG));

    $this->deleteJson("/api/v1/fleet-documents/{$id}")->assertNoContent();
    Storage::disk('fleet_docs')->assertMissing($doc->path);
    expect(BusinessContext::run($b, fn () => FleetDocument::find($id)))->toBeNull();
});

it('accepts a PDF for a driver and a guarantor', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = fdocDriver($b);
    $g = BusinessContext::run($b, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000001']));

    $this->post('/api/v1/fleet-documents', ['owner_type' => 'driver', 'owner_id' => $d->id, 'kind' => 'licence', 'file' => fdocPdf()], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.mime', 'application/pdf');
    $this->post('/api/v1/fleet-documents', ['owner_type' => 'guarantor', 'owner_id' => $g->id, 'kind' => 'national_id', 'file' => fdocPdf()], ['Accept' => 'application/json'])
        ->assertCreated();
});

it('stores the MIME detected from the content, not the one the client sent', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC2');

    $id = $this->post('/api/v1/fleet-documents', ['owner_type' => 'vehicle', 'owner_id' => $v->id, 'kind' => 'insurance', 'file' => fdocPng('scan.pdf', 'application/pdf')], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.mime', 'image/png')->json('data.id');

    expect(BusinessContext::run($b, fn () => FleetDocument::findOrFail($id))->path)->toEndWith('.png');
});

it('refuses a kind not allowed for the owner', function (string $ownerType, string $kind) {
    $b = fltBusiness();
    fltActAs($b);
    $ownerId = $ownerType === 'vehicle' ? fltVehicle($b, fltType($b), 'DOC3')->id : fdocDriver($b)->id;

    $this->post('/api/v1/fleet-documents', ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'kind' => $kind, 'file' => fdocPng()], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('kind');
})->with([['vehicle', 'licence'], ['vehicle', 'national_id'], ['driver', 'registration_card'], ['driver', 'insurance']]);

it('refuses a file over 5 MB', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC4');

    $big = fdocFile('big.pdf', "%PDF-1.4\n".str_repeat('0', 6 * 1024 * 1024), 'application/pdf');
    $this->post('/api/v1/fleet-documents', ['owner_type' => 'vehicle', 'owner_id' => $v->id, 'kind' => 'other', 'file' => $big], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');
    expect(Storage::disk('fleet_docs')->allFiles())->toBe([]);
});

it('refuses files that are not JPG, PNG, WebP or PDF', function (string $name, string $contents) {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC5');

    $this->post('/api/v1/fleet-documents', ['owner_type' => 'vehicle', 'owner_id' => $v->id, 'kind' => 'other', 'file' => fdocFile($name, $contents)], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file');
    expect(Storage::disk('fleet_docs')->allFiles())->toBe([]);
})->with([
    'exe' => ['tool.exe', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff\x00\x00".str_repeat("\x00", 64)],
    'text named .jpg' => ['photo.jpg', 'just some text, not an image'],
    'html named .pdf' => ['card.pdf', '<html><script>alert(1)</script></html>'],
]);

it('refuses the 21st document of a record', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC6');
    for ($i = 0; $i < 20; $i++) {
        fdocRow($b, 'vehicle', $v->id);
    }

    $this->post('/api/v1/fleet-documents', ['owner_type' => 'vehicle', 'owner_id' => $v->id, 'kind' => 'photo', 'file' => fdocPng()], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.file.0', 'A record can have at most 20 documents.');
    expect(Storage::disk('fleet_docs')->allFiles())->toHaveCount(20);
});

it('refuses an owner that does not exist in this business', function (string $ownerType) {
    $other = fltBusiness();
    $ownerId = match ($ownerType) {
        'vehicle' => fltVehicle($other, fltType($other), 'OTH1')->id,
        'driver' => fdocDriver($other)->id,
        'guarantor' => BusinessContext::run($other, fn () => Guarantor::create(['driver_id' => fdocDriver($other)->id, 'full_name' => 'G', 'phone' => '255700000002']))->id,
    };
    $b = fltBusiness();
    fltActAs($b);

    $kind = $ownerType === 'vehicle' ? 'photo' : 'licence';
    $this->post('/api/v1/fleet-documents', ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'kind' => $kind, 'file' => fdocPng()], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('owner_id');
    $this->getJson("/api/v1/fleet-documents?owner_type={$ownerType}&owner_id={$ownerId}")
        ->assertStatus(422)->assertJsonValidationErrors('owner_id');
    $this->post('/api/v1/fleet-documents', ['owner_type' => $ownerType, 'owner_id' => 999999999, 'kind' => $kind, 'file' => fdocPng()], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('owner_id');
    expect(Storage::disk('fleet_docs')->allFiles())->toBe([]);
})->with(['vehicle', 'driver', 'guarantor']);

it('answers 404 for another business\'s document id', function () {
    $other = fltBusiness();
    $doc = fdocRow($other, 'vehicle', fltVehicle($other, fltType($other), 'OTH2')->id);
    $b = fltBusiness();
    fltActAs($b);

    $this->get("/api/v1/fleet-documents/{$doc->id}/file")->assertNotFound();
    $this->deleteJson("/api/v1/fleet-documents/{$doc->id}")->assertNotFound();
    Storage::disk('fleet_docs')->assertExists($doc->path);
    expect(BusinessContext::run($other, fn () => FleetDocument::find($doc->id)))->not->toBeNull();
});

it('checks the permission of the owner type', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'DOC7');
    $d = fdocDriver($b);
    $vDoc = fdocRow($b, 'vehicle', $v->id);
    $dDoc = fdocRow($b, 'driver', $d->id);
    $upload = fn (string $type, int $id, string $kind) => $this->post('/api/v1/fleet-documents', ['owner_type' => $type, 'owner_id' => $id, 'kind' => $kind, 'file' => fdocPng()], ['Accept' => 'application/json']);

    // View only: list and download, nothing else.
    fltActAs($b, ['fleet.view']);
    $this->getJson("/api/v1/fleet-documents?owner_type=vehicle&owner_id={$v->id}")->assertOk();
    $this->get("/api/v1/fleet-documents/{$vDoc->id}/file")->assertOk();
    $upload('vehicle', $v->id, 'photo')->assertForbidden()->assertJsonPath('permission', 'fleet.manage');
    $upload('driver', $d->id, 'photo')->assertForbidden()->assertJsonPath('permission', 'drivers.manage');
    $this->deleteJson("/api/v1/fleet-documents/{$vDoc->id}")->assertForbidden();
    $this->deleteJson("/api/v1/fleet-documents/{$dDoc->id}")->assertForbidden();

    // drivers.manage: driver documents only.
    fltActAs($b, ['fleet.view', 'drivers.manage']);
    $upload('vehicle', $v->id, 'photo')->assertForbidden();
    $this->deleteJson("/api/v1/fleet-documents/{$vDoc->id}")->assertForbidden();
    $upload('driver', $d->id, 'photo')->assertCreated();
    $this->deleteJson("/api/v1/fleet-documents/{$dDoc->id}")->assertNoContent();

    // fleet.manage: vehicle documents only.
    fltActAs($b, ['fleet.view', 'fleet.manage']);
    $upload('driver', $d->id, 'photo')->assertForbidden();
    $upload('vehicle', $v->id, 'photo')->assertCreated();
    $this->deleteJson("/api/v1/fleet-documents/{$vDoc->id}")->assertNoContent();

    // No fleet.view: no list, no download.
    fltActAs($b, ['fleet.manage']);
    $this->getJson("/api/v1/fleet-documents?owner_type=vehicle&owner_id={$v->id}")->assertForbidden();
    $this->get('/api/v1/fleet-documents/'.BusinessContext::run($b, fn () => FleetDocument::where('owner_type', 'vehicle')->value('id')).'/file')->assertForbidden();
});

it('is not available to a retail business', function () {
    $retail = Business::create([
        'name' => 'R', 'slug' => 'fdoc-r-'.uniqid(), 'owner_name' => 'O', 'industry' => 'retail', 'business_type' => 'retail', 'is_active' => true,
        'plan_id' => Plan::where('code', 'professional')->value('id'), 'modules' => Business::MODULES,
        'trial_ends_at' => now()->addDays(20)->toDateString(),
    ])->refresh();
    BusinessContext::run($retail, fn () => BusinessDefaults::seed('retail'));
    fltActAs($retail);

    $this->getJson('/api/v1/fleet-documents?owner_type=vehicle&owner_id=1')->assertForbidden()->assertJsonPath('code', 'business_type_mismatch');
    $this->get('/api/v1/fleet-documents/1/file')->assertForbidden()->assertJsonPath('code', 'business_type_mismatch');
});

it('sends a safe file name in the download header', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC8');

    $id = $this->post('/api/v1/fleet-documents', ['owner_type' => 'vehicle', 'owner_id' => $v->id, 'kind' => 'photo', 'file' => fdocPng("evil\"\r\nSet-Cookie: a=b;\\..\\gari ya Ñ.png")], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    $header = $this->get("/api/v1/fleet-documents/{$id}/file")->assertOk()->headers->get('Content-Disposition');
    expect($header)->toStartWith('inline; ')
        ->not->toContain("\r")->not->toContain("\n")->not->toContain('\\')
        ->and(substr_count($header, '"'))->toBeLessThanOrEqual(2);
    // Exactly one filename= and at most one filename*=; nothing smuggled after them.
    expect(preg_match('/^inline; filename=("[^"]*"|[^;"]*)(; filename\*=utf-8\'\'[^;"\s]*)?$/', $header))->toBe(1);
});

it('deletes a vehicle\'s document files with the vehicle', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC9');
    $doc = fdocRow($b, 'vehicle', $v->id, 'photo');

    $this->deleteJson("/api/v1/vehicles/{$v->id}")->assertNoContent();
    Storage::disk('fleet_docs')->assertMissing($doc->path);
    expect(BusinessContext::run($b, fn () => FleetDocument::find($doc->id)))->toBeNull();
});

it('deletes a driver\'s and its guarantors\' document files with the driver', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = fdocDriver($b);
    $g = BusinessContext::run($b, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000001']));
    $dDoc = fdocRow($b, 'driver', $d->id, 'licence');
    $gDoc = fdocRow($b, 'guarantor', $g->id, 'national_id');

    $this->deleteJson("/api/v1/drivers/{$d->id}")->assertNoContent();
    Storage::disk('fleet_docs')->assertMissing($dDoc->path);
    Storage::disk('fleet_docs')->assertMissing($gDoc->path);
});

it('deletes a guarantor\'s document files with the guarantor', function () {
    $b = fltBusiness();
    fltActAs($b);
    $d = fdocDriver($b);
    $g = BusinessContext::run($b, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000001']));
    $gDoc = fdocRow($b, 'guarantor', $g->id, 'photo');
    $dDoc = fdocRow($b, 'driver', $d->id, 'photo');

    $this->deleteJson("/api/v1/guarantors/{$g->id}")->assertNoContent();
    Storage::disk('fleet_docs')->assertMissing($gDoc->path);
    Storage::disk('fleet_docs')->assertExists($dDoc->path);
});

it('keeps the files when the transaction that deletes the rows rolls back', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'DOC10');
    $doc = fdocRow($b, 'vehicle', $v->id);

    try {
        BusinessContext::run($b, fn () => DB::transaction(function () use ($v) {
            FleetDocuments::deleteFor('vehicle', $v->id);
            throw new RuntimeException('boom');
        }));
    } catch (RuntimeException) {
    }

    Storage::disk('fleet_docs')->assertExists($doc->path);
    expect(BusinessContext::run($b, fn () => FleetDocument::find($doc->id)))->not->toBeNull();

    BusinessContext::run($b, fn () => DB::transaction(fn () => FleetDocuments::deleteFor('vehicle', $v->id)));
    Storage::disk('fleet_docs')->assertMissing($doc->path);
});

it('locks the owner row before deleting its documents', function (string $ownerType) {
    $b = fltBusiness();
    $d = fdocDriver($b);
    $ownerId = match ($ownerType) {
        'vehicle' => fltVehicle($b, fltType($b), 'DOC12')->id,
        'driver' => $d->id,
        'guarantor' => BusinessContext::run($b, fn () => Guarantor::create(['driver_id' => $d->id, 'full_name' => 'G', 'phone' => '255700000003']))->id,
    };
    fdocRow($b, $ownerType, $ownerId);
    $table = ['vehicle' => 'vehicles', 'driver' => 'drivers', 'guarantor' => 'guarantors'][$ownerType];

    $sql = [];
    DB::listen(function ($q) use (&$sql) {
        $sql[] = strtolower($q->sql);
    });
    BusinessContext::run($b, fn () => DB::transaction(fn () => FleetDocuments::deleteFor($ownerType, $ownerId)));

    $lock = collect($sql)->search(fn ($s) => str_contains($s, '"'.$table.'"') && str_contains($s, 'for update'));
    $delete = collect($sql)->search(fn ($s) => str_starts_with($s, 'delete from "fleet_documents"'));
    $read = collect($sql)->search(fn ($s) => str_contains($s, 'from "fleet_documents"'));
    expect($lock)->toBeInt()->and($read)->toBeInt()->and($delete)->toBeInt()
        ->and($lock)->toBeLessThan($read)->and($lock)->toBeLessThan($delete);
})->with(['vehicle', 'driver', 'guarantor']);

it('removes the new file when the row cannot be saved', function () {
    $b = fltBusiness();
    fltActAs($b);
    $v = fltVehicle($b, fltType($b), 'DOC11');
    // A listener cannot be removed alone (flushing would drop BelongsToBusiness's too): disarm it after.
    $armed = true;
    FleetDocument::creating(function () use (&$armed) {
        if ($armed) {
            throw new RuntimeException('insert failed');
        }
    });

    try {
        $this->withoutExceptionHandling()->post('/api/v1/fleet-documents', ['owner_type' => 'vehicle', 'owner_id' => $v->id, 'kind' => 'photo', 'file' => fdocPng()], ['Accept' => 'application/json']);
        $this->fail('expected the insert to fail');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('insert failed');
    } finally {
        $armed = false;
    }

    expect(Storage::disk('fleet_docs')->allFiles())->toBe([]);
});

it('keeps fleet documents off every public URL', function () {
    $links = config('filesystems.links');
    expect($links)->not->toHaveKey(public_path('storage'))
        ->and($links)->toBe([public_path('storage/logos') => storage_path('app/public/logos')]);
    foreach ($links as $target) {
        expect(str_replace('\\', '/', $target))->not->toContain('fleet-docs');
    }

    $disk = config('filesystems.disks.fleet_docs');
    expect($disk['driver'])->toBe('local')
        ->and($disk['root'])->toBe(storage_path('app/public/fleet-docs'))
        ->and($disk['visibility'])->toBe('private')
        ->and($disk)->not->toHaveKey('url');
});

it('keeps logo URLs at /storage/logos', function () {
    $b = fltBusiness();
    $b->forceFill(['settings' => array_merge($b->settings ?? [], ['logo_path' => 'logos/'.$b->id.'-abc.png'])])->save();

    expect(parse_url($b->refresh()->logoUrl(), PHP_URL_PATH))->toBe('/storage/logos/'.$b->id.'-abc.png');
});

it('prepares only the narrowed storage link at container start', function () {
    $script = file_get_contents(base_path('docker-start.sh'));

    expect($script)->toContain('"${PUBLIC_STORAGE}/fleet-docs"')
        ->toContain('storage:link --force');
    $mkdir = strpos($script, 'mkdir -p "${PUBLIC_LINKS}"');
    $unlink = strpos($script, 'if [ -L "${PUBLIC_LINKS}" ]');
    $link = strpos($script, 'php artisan storage:link');
    expect($unlink)->toBeInt()->and($mkdir)->toBeInt()
        ->and($unlink)->toBeLessThan($mkdir)->and($mkdir)->toBeLessThan($link);

    $bash = Process::run(['bash', '-n', base_path('docker-start.sh')]);
    if (str_contains($bash->errorOutput(), 'not recognized') || $bash->exitCode() === 127) {
        $this->markTestSkipped('bash is not available');
    }
    expect($bash->exitCode())->toBe(0, $bash->errorOutput());
});
