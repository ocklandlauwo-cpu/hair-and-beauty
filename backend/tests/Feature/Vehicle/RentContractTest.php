<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\Guarantor;
use App\Models\RentalAgreement;
use App\Services\Rent\RentContract;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/* Vehicle: contract PDF and signed copy (17 Dec 2026). */

require_once __DIR__.'/fleet_helpers.php';

beforeEach(fn () => Storage::fake('fleet_docs'));

function rcDate(int $offset): string
{
    return Carbon::now('Africa/Dar_es_Salaam')->addDays($offset)->toDateString();
}

/** A driver with a guarantor assigned (through the API) to a new vehicle, with the given rent. */
function rcAgreement(Business $b, string $plate, array $rent): RentalAgreement
{
    $v = fltVehicle($b, fltType($b), $plate);
    BusinessContext::run($b, fn () => $v->update(['make' => 'Bajaj', 'model' => 'Boxer', 'year' => 2023, 'chassis_number' => 'CH-'.$plate]));
    $d = BusinessContext::run($b, function () use ($plate) {
        $d = Driver::create(['full_name' => 'Asha Juma '.$plate, 'phone' => '2557'.str_pad((string) (crc32($plate) % 100000000), 8, '0', STR_PAD_LEFT), 'national_id' => 'NID-'.$plate, 'licence_number' => 'LIC-'.$plate]);
        Guarantor::create(['driver_id' => $d->id, 'full_name' => 'Mzee Juma', 'phone' => '255700111222', 'relationship' => 'Father']);

        return $d;
    });
    fltActAs($b);
    test()->postJson('/api/v1/assignments', ['vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rcDate(-3), 'rent' => $rent])->assertCreated();

    return BusinessContext::run($b, fn () => RentalAgreement::where('vehicle_id', $v->id)->firstOrFail());
}

function rcHtml(Business $b, RentalAgreement $a): string
{
    return BusinessContext::run($b, fn () => view('rent.contract', RentContract::view(RentContract::snapshot(RentalAgreement::findOrFail($a->id))))->render());
}

it('downloads a contract PDF holding the parties, vehicle, rent and the business terms', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RC1', ['frequency' => 'monthly', 'due_day' => 15, 'amount' => 300000, 'grace_days' => 2]);
    $this->putJson('/api/v1/business/settings', ['contract_terms_sw' => 'Dereva atatunza chombo.', 'contract_terms_en' => 'The driver keeps the vehicle in good order.'])->assertOk();

    $this->get("/api/v1/rental-agreements/{$a->id}/contract")->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $html = rcHtml($b, $a);
    expect($html)->toContain('Asha Juma RC1')->toContain('NID-RC1')->toContain('LIC-RC1')
        ->toContain('Mzee Juma')->toContain('RC1')->toContain('Bajaj')->toContain('CH-RC1')
        ->toContain('300,000')->toContain('Kila mwezi')->toContain('Monthly')->toContain('15')
        ->toContain('Dereva atatunza chombo.')->toContain('The driver keeps the vehicle in good order.')
        ->toContain('Mashahidi')->toContain('Witnesses');
});

it('shows the rent-to-own amounts, and says when the business has written no terms', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RC2', ['frequency' => 'daily', 'amount' => 10000, 'kind' => 'rent_to_own', 'contract_total' => 2400000, 'purchase_deposit' => 200000, 'cash_value' => 1800000]);

    $html = rcHtml($b, $a);
    expect($html)->toContain('2,400,000')->toContain('200,000')->toContain('1,800,000')->toContain('2,200,000')
        ->toContain('Kodi hadi umiliki')->toContain('Rent-to-own')
        ->toContain('No additional terms have been written');
});

it('escapes the business terms', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RC3', ['frequency' => 'daily', 'amount' => 10000]);
    $this->putJson('/api/v1/business/settings', ['contract_terms_en' => '<script>x</script> line'])->assertOk();

    expect(rcHtml($b, $a))->not->toContain('<script>x</script>')->toContain('&lt;script&gt;');
});

it('needs rent.view for the contract and settings.manage on a vehicle business for the terms', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RC4', ['frequency' => 'daily', 'amount' => 10000]);

    fltActAs($b, ['fleet.view']);
    $this->get("/api/v1/rental-agreements/{$a->id}/contract")->assertForbidden();
    $this->putJson('/api/v1/business/settings', ['contract_terms_en' => 'x'])->assertForbidden();

    fltActAs($b);
    $this->putJson('/api/v1/business/settings', ['contract_terms_en' => str_repeat('a', 10001)])->assertUnprocessable()->assertJsonValidationErrors('contract_terms_en');
    $this->putJson('/api/v1/business/settings', ['contract_terms_en' => 'Short terms.'])->assertOk();
    $this->getJson('/api/v1/auth/me')->assertJsonPath('data.business.contract_terms.en', 'Short terms.');
});

it('refuses contract terms on a retail business', function () {
    \Laravel\Sanctum\Sanctum::actingAs(\App\Models\User::factory()->admin()->create());
    $this->putJson('/api/v1/business/settings', ['contract_terms_en' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('contract_terms_en');
});

it('keeps the signed copy with the agreement, writing with rent.manage only', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RC5', ['frequency' => 'daily', 'amount' => 10000]);
    $pdf = function () {
        $path = tempnam(sys_get_temp_dir(), 'rc');
        file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        return new UploadedFile($path, 'signed.pdf', 'application/pdf', null, true);
    };

    $this->post('/api/v1/fleet-documents', ['owner_type' => 'agreement', 'owner_id' => $a->id, 'kind' => 'signed_contract', 'file' => $pdf()], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.kind', 'signed_contract');
    $this->getJson("/api/v1/fleet-documents?owner_type=agreement&owner_id={$a->id}")->assertOk()->assertJsonCount(1, 'data');
    $this->post('/api/v1/fleet-documents', ['owner_type' => 'agreement', 'owner_id' => 999999, 'kind' => 'signed_contract', 'file' => $pdf()], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('owner_id');

    fltActAs($b, ['fleet.view', 'rent.view']);
    $this->post('/api/v1/fleet-documents', ['owner_type' => 'agreement', 'owner_id' => $a->id, 'kind' => 'signed_contract', 'file' => $pdf()], ['Accept' => 'application/json'])
        ->assertForbidden();
});

it('shows driver and guarantor details in the contract only to users who may see them', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RC6', ['frequency' => 'daily', 'amount' => 10000]);

    // rent.view alone does not include driver IDs, addresses and guarantors.
    fltActAs($b, ['rent.view']);
    $this->get("/api/v1/rental-agreements/{$a->id}/contract")->assertForbidden();

    fltActAs($b, ['rent.view', 'fleet.view']);
    $this->get("/api/v1/rental-agreements/{$a->id}/contract")->assertOk();
});

it('lets only rent viewers read an agreement\'s signed copy', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RC7', ['frequency' => 'daily', 'amount' => 10000]);
    $path = tempnam(sys_get_temp_dir(), 'rc');
    file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    $id = $this->post('/api/v1/fleet-documents', ['owner_type' => 'agreement', 'owner_id' => $a->id, 'kind' => 'signed_contract', 'file' => new UploadedFile($path, 's.pdf', 'application/pdf', null, true)], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    fltActAs($b, ['fleet.view']);
    $this->getJson("/api/v1/fleet-documents?owner_type=agreement&owner_id={$a->id}")->assertForbidden();
    $this->get("/api/v1/fleet-documents/{$id}/file")->assertForbidden();

    fltActAs($b, ['fleet.view', 'rent.view']);
    $this->getJson("/api/v1/fleet-documents?owner_type=agreement&owner_id={$a->id}")->assertOk()->assertJsonCount(1, 'data');
    $this->get("/api/v1/fleet-documents/{$id}/file")->assertOk();
});

// --- Contract versions and owner approval (FR-06) ---------------------------

function rcSignedPdf(): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'rc');
    file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

    return new UploadedFile($path, 'signed.pdf', 'application/pdf', null, true);
}

function rcUploadSigned(int $contractId): void
{
    test()->post('/api/v1/fleet-documents', ['owner_type' => 'contract', 'owner_id' => $contractId, 'kind' => 'signed_contract', 'file' => rcSignedPdf()], ['Accept' => 'application/json'])
        ->assertCreated();
}

it('issues numbered versions that freeze the contract, superseding earlier ones', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RCV1', ['frequency' => 'daily', 'amount' => 10000]);
    $this->putJson('/api/v1/business/settings', ['contract_terms_en' => 'Old terms.'])->assertOk();

    $v1 = $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->assertCreated()
        ->assertJsonPath('data.version', 1)->assertJsonPath('data.status', 'issued')->assertJsonPath('data.signed', false)->json('data.id');

    // Terms and rent change after issue: v1 keeps what was issued.
    $this->putJson('/api/v1/business/settings', ['contract_terms_en' => 'New terms.'])->assertOk();
    BusinessContext::run($b, fn () => RentalAgreement::find($a->id)->terms()->first()->update(['amount' => 12345]));
    $v1Html = BusinessContext::run($b, function () use ($v1) {
        $c = \App\Models\RentalContract::findOrFail($v1);

        return view('rent.contract', RentContract::view($c->snapshot, $c))->render();
    });
    expect($v1Html)->toContain('Old terms.')->not->toContain('New terms.')->toContain('10,000')->toContain('Version 1')->not->toContain('RASIMU');
    $this->get("/api/v1/rental-contracts/{$v1}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->assertCreated()->assertJsonPath('data.version', 2);
    $list = $this->getJson("/api/v1/rental-agreements/{$a->id}/contracts")->assertOk()->json('data');
    expect(array_column($list, 'version'))->toBe([2, 1])
        ->and(array_column($list, 'status'))->toBe(['issued', 'superseded']);

    // The live preview is marked as a draft.
    expect(rcHtml($b, $a))->toContain('RASIMU / DRAFT')->toContain('New terms.');
});

it('approves only the latest issued version, once, after its signed copy is uploaded', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RCV2', ['frequency' => 'daily', 'amount' => 10000]);
    $v1 = $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->json('data.id');

    $this->postJson("/api/v1/rental-contracts/{$v1}/approve")->assertUnprocessable()
        ->assertJsonPath('errors.contract.0', 'Upload the signed copy of this version first.');
    $this->getJson("/api/v1/rental-agreements/{$a->id}")->assertJsonPath('data.contract_version.status', 'issued')->assertJsonPath('data.contract_version.signed', false);

    rcUploadSigned($v1);
    $this->postJson("/api/v1/rental-contracts/{$v1}/approve")->assertOk()
        ->assertJsonPath('data.status', 'approved')->assertJsonPath('data.signed', true)->assertJsonPath('data.approved_by', fn ($n) => $n !== null);
    $this->postJson("/api/v1/rental-contracts/{$v1}/approve")->assertUnprocessable()->assertJsonPath('errors.contract.0', 'This version is already approved.');
    $this->getJson("/api/v1/rental-agreements/{$a->id}")->assertJsonPath('data.contract_version.version', 1)->assertJsonPath('data.contract_version.status', 'approved');

    // A new version supersedes the approved one; the old one can no longer be approved.
    $v2 = $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->json('data.id');
    $this->postJson("/api/v1/rental-contracts/{$v1}/approve")->assertUnprocessable()->assertJsonPath('errors.contract.0', 'A newer version exists. Approve the latest version.');
    $this->getJson("/api/v1/rental-agreements/{$a->id}")->assertJsonPath('data.contract_version.version', 2)->assertJsonPath('data.contract_version.status', 'issued');
    expect($v2)->toBeInt();
});

it('needs the right permissions to issue, read and approve versions', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RCV3', ['frequency' => 'daily', 'amount' => 10000]);
    $v1 = $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->json('data.id');
    rcUploadSigned($v1);

    fltActAs($b, ['rent.manage', 'rent.view']);
    $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->assertForbidden();   // no fleet.view
    $this->get("/api/v1/rental-contracts/{$v1}/pdf")->assertForbidden();
    $this->postJson("/api/v1/rental-contracts/{$v1}/approve")->assertForbidden();          // no contracts.approve
    $this->getJson("/api/v1/rental-agreements/{$a->id}/contracts")->assertOk();

    fltActAs($b, ['fleet.view']);
    $this->getJson("/api/v1/fleet-documents?owner_type=contract&owner_id={$v1}")->assertForbidden(); // no rent.view

    fltActAs($b, ['rent.view', 'contracts.approve']);
    $this->postJson("/api/v1/rental-contracts/{$v1}/approve")->assertOk();
});

it('refuses a new version once ownership is transferred', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RCV4', ['frequency' => 'daily', 'amount' => 10000, 'kind' => 'rent_to_own', 'contract_total' => 30000]);
    $this->postJson('/api/v1/rent-payments', ['rental_agreement_id' => $a->id, 'amount' => 30000, 'paid_on' => rcDate(0), 'payment_method' => 'cash'])->assertCreated();
    $this->postJson("/api/v1/rental-agreements/{$a->id}/transfer", ['transferred_on' => rcDate(0), 'reference' => 'Sale 1'])->assertOk();

    $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->assertUnprocessable()
        ->assertJsonPath('errors.agreement.0', 'A transferred agreement gets no new contract version.');
});

it('freezes a version\'s documents once it is approved or superseded', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RCV5', ['frequency' => 'daily', 'amount' => 10000]);
    $v1 = $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->json('data.id');
    rcUploadSigned($v1);
    $docId = $this->getJson("/api/v1/fleet-documents?owner_type=contract&owner_id={$v1}")->json('data.0.id');
    $this->postJson("/api/v1/rental-contracts/{$v1}/approve")->assertOk();

    $this->deleteJson("/api/v1/fleet-documents/{$docId}")->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'This contract version is approved: its documents can no longer change.');
    $this->post('/api/v1/fleet-documents', ['owner_type' => 'contract', 'owner_id' => $v1, 'kind' => 'other', 'file' => rcSignedPdf()], ['Accept' => 'application/json'])
        ->assertUnprocessable();

    $v2 = $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->json('data.id');
    $this->post('/api/v1/fleet-documents', ['owner_type' => 'contract', 'owner_id' => $v1, 'kind' => 'other', 'file' => rcSignedPdf()], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonPath('errors.file.0', 'This contract version is superseded: its documents can no longer change.');
    rcUploadSigned($v2); // the issued version still takes its signed copy
});

it('prints the handover mileage and condition on the contract', function () {
    $b = fltBusiness();
    $v = fltVehicle($b, fltType($b), 'RCH1');
    $d = BusinessContext::run($b, fn () => Driver::create(['full_name' => 'Driver RCH1', 'phone' => '255799000777']));
    fltActAs($b);
    $this->postJson('/api/v1/assignments', [
        'vehicle_id' => $v->id, 'driver_id' => $d->id, 'starts_on' => rcDate(-1),
        'start_mileage' => 45210, 'start_condition' => 'Seat cover torn.',
        'rent' => ['frequency' => 'daily', 'amount' => 10000],
    ])->assertCreated();
    $a = BusinessContext::run($b, fn () => RentalAgreement::where('vehicle_id', $v->id)->firstOrFail());

    expect(rcHtml($b, $a))->toContain('Makabidhiano')->toContain('Handover')->toContain('45,210')->toContain('Seat cover torn.');
});

it('freezes the logo with an issued version', function () {
    $b = fltBusiness();
    $a = rcAgreement($b, 'RCL1', ['frequency' => 'daily', 'amount' => 10000]);
    $v1 = $this->postJson("/api/v1/rental-agreements/{$a->id}/contracts")->json('data.id');

    $snapshot = BusinessContext::run($b, fn () => \App\Models\RentalContract::findOrFail($v1)->snapshot);
    expect($snapshot)->toHaveKey('logo');
    // Whatever the business logo becomes later, v1 renders the one it was issued with.
    $view = BusinessContext::run($b, function () use ($v1) {
        $c = \App\Models\RentalContract::findOrFail($v1);

        return RentContract::view(['logo' => 'data:image/png;base64,FROZEN'] + $c->snapshot, $c);
    });
    expect($view['brandLogo'])->toBe('data:image/png;base64,FROZEN');
});
