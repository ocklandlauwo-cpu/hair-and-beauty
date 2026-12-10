<?php

use App\Models\Business;
use App\Models\Driver;
use App\Models\FleetDocument;
use App\Models\Vehicle;
use App\Support\BusinessContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function fleetBusiness(): Business
{
    return Business::create(['name' => 'Fleet Test', 'slug' => 'fleet-test-'.uniqid(), 'owner_name' => 'Owner', 'industry' => 'vehicle']);
}

/** Runs $fn in a business context inside a transaction that is always rolled back. */
function fleetRolledBack(Business $b, callable $fn): mixed
{
    return BusinessContext::run($b, function () use ($fn) {
        DB::beginTransaction();
        try {
            return $fn();
        } finally {
            DB::rollBack();
        }
    });
}

function fleetType(string $name = 'Motorcycle'): int
{
    return DB::table('vehicle_types')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
}

function fleetVehicle(int $typeId, array $over = []): int
{
    static $n = 0;
    $n++;

    return DB::table('vehicles')->insertGetId(array_merge([
        'vehicle_type_id' => $typeId, 'plate_number' => "T{$n}ABC", 'created_at' => now(), 'updated_at' => now(),
    ], $over));
}

function fleetDriver(array $over = []): int
{
    static $n = 0;
    $n++;

    return DB::table('drivers')->insertGetId(array_merge([
        'full_name' => "Driver {$n}", 'phone' => '2557000000'.$n, 'created_at' => now(), 'updated_at' => now(),
    ], $over));
}

function fleetAssign(int $vehicleId, int $driverId, array $over = []): int
{
    return DB::table('vehicle_assignments')->insertGetId(array_merge([
        'vehicle_id' => $vehicleId, 'driver_id' => $driverId, 'starts_on' => '2026-01-01',
        'created_at' => now(), 'updated_at' => now(),
    ], $over));
}

function fleetFails(callable $fn): void
{
    // Savepoint so a failed statement does not abort the surrounding transaction.
    DB::beginTransaction();
    try {
        expect($fn)->toThrow(QueryException::class);
    } finally {
        DB::rollBack();
    }
}

it('keeps every fleet table tenant-isolated', function () {
    $a = fleetBusiness();
    $b = fleetBusiness();

    $ids = BusinessContext::run($a, function () use ($a) {
        DB::beginTransaction();
        $t = fleetType();
        $v = fleetVehicle($t);
        $d = fleetDriver();
        $g = DB::table('guarantors')->insertGetId(['driver_id' => $d, 'full_name' => 'G', 'phone' => '255700', 'created_at' => now(), 'updated_at' => now()]);
        $as = fleetAssign($v, $d);
        $sc = DB::table('vehicle_status_changes')->insertGetId(['vehicle_id' => $v, 'to_status' => 'available', 'created_at' => now()]);
        $doc = DB::table('fleet_documents')->insertGetId([
            'owner_type' => 'vehicle', 'owner_id' => $v, 'kind' => 'photo', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg',
            'size_bytes' => 10, 'path' => 'x/'.uniqid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        expect((int) DB::table('vehicles')->where('id', $v)->value('business_id'))->toBe($a->id);
        // Visible to the owning business inside the transaction; keep the rows for the other-business check.
        DB::commit();

        return compact('t', 'v', 'd', 'g', 'as', 'sc', 'doc');
    });

    try {
        $tables = ['t' => 'vehicle_types', 'v' => 'vehicles', 'd' => 'drivers', 'g' => 'guarantors', 'as' => 'vehicle_assignments', 'sc' => 'vehicle_status_changes', 'doc' => 'fleet_documents'];
        BusinessContext::run($b, function () use ($tables, $ids) {
            foreach ($tables as $k => $table) {
                expect(DB::table($table)->where('id', $ids[$k])->exists())->toBeFalse("{$table} leaked across businesses");
            }
        });
        BusinessContext::run($a, function () use ($tables, $ids) {
            foreach ($tables as $k => $table) {
                expect(DB::table($table)->where('id', $ids[$k])->exists())->toBeTrue();
            }
        });
    } finally {
        BusinessContext::run($a, function () {
            foreach (['fleet_documents', 'vehicle_status_changes', 'vehicle_assignments', 'guarantors', 'drivers', 'vehicles', 'vehicle_types'] as $table) {
                DB::table($table)->delete();
            }
        });
    }
});

it('rejects a second open assignment for the same vehicle or driver, allows one after ending', function () {
    fleetRolledBack(fleetBusiness(), function () {
        $t = fleetType();
        $v1 = fleetVehicle($t);
        $v2 = fleetVehicle($t);
        $d1 = fleetDriver();
        $d2 = fleetDriver();
        fleetAssign($v1, $d1);

        fleetFails(fn () => fleetAssign($v1, $d2));
        fleetFails(fn () => fleetAssign($v2, $d1));

        DB::table('vehicle_assignments')->where('vehicle_id', $v1)->update(['ends_on' => '2026-02-01']);
        fleetAssign($v1, $d2);
        fleetAssign($v2, $d1);
        expect(DB::table('vehicle_assignments')->count())->toBe(3);
    });
});

it('rejects ends_on before starts_on', function () {
    fleetRolledBack(fleetBusiness(), function () {
        $v = fleetVehicle(fleetType());
        $d = fleetDriver();
        fleetFails(fn () => fleetAssign($v, $d, ['starts_on' => '2026-05-01', 'ends_on' => '2026-04-01']));
        fleetAssign($v, $d, ['starts_on' => '2026-05-01', 'ends_on' => '2026-05-01']);
    });
});

it('keeps plate unique among non-disposed vehicles only', function () {
    fleetRolledBack(fleetBusiness(), function () {
        $t = fleetType();
        $first = fleetVehicle($t, ['plate_number' => 'MC123ABC', 'chassis_number' => 'CH1', 'engine_number' => 'EN1']);
        fleetFails(fn () => fleetVehicle($t, ['plate_number' => 'MC123ABC']));
        fleetFails(fn () => fleetVehicle($t, ['chassis_number' => 'CH1']));
        fleetFails(fn () => fleetVehicle($t, ['engine_number' => 'EN1']));
        // Null chassis/engine never collide.
        fleetVehicle($t);
        fleetVehicle($t);

        DB::table('vehicles')->where('id', $first)->update(['status' => 'disposed']);
        fleetVehicle($t, ['plate_number' => 'MC123ABC', 'chassis_number' => 'CH1', 'engine_number' => 'EN1']);
    });
});

it('keeps the same plate allowed in two different businesses', function () {
    foreach ([fleetBusiness(), fleetBusiness()] as $b) {
        fleetRolledBack($b, fn () => fleetVehicle(fleetType(), ['plate_number' => 'SAME1']));
    }
    expect(true)->toBeTrue();
});

it('makes vehicle type names unique case-insensitively per business', function () {
    fleetRolledBack(fleetBusiness(), function () {
        fleetType('Bajaj');
        fleetFails(fn () => fleetType('bajaj'));
    });
});

it('rejects unknown statuses, kinds and bad numbers', function () {
    fleetRolledBack(fleetBusiness(), function () {
        $t = fleetType();
        $v = fleetVehicle($t);
        fleetFails(fn () => fleetVehicle($t, ['status' => 'bogus']));
        fleetFails(fn () => fleetVehicle($t, ['purchase_cost' => -1]));
        fleetFails(fn () => fleetDriver(['status' => 'bogus']));
        $doc = ['owner_type' => 'vehicle', 'owner_id' => $v, 'kind' => 'photo', 'original_name' => 'a', 'mime' => 'image/png', 'size_bytes' => 5, 'created_at' => now(), 'updated_at' => now()];
        fleetFails(fn () => DB::table('fleet_documents')->insert(array_merge($doc, ['path' => 'p1', 'kind' => 'bogus'])));
        fleetFails(fn () => DB::table('fleet_documents')->insert(array_merge($doc, ['path' => 'p2', 'owner_type' => 'bogus'])));
        fleetFails(fn () => DB::table('fleet_documents')->insert(array_merge($doc, ['path' => 'p3', 'size_bytes' => 0])));
        DB::table('fleet_documents')->insert(array_merge($doc, ['path' => 'p4']));
        fleetFails(fn () => DB::table('fleet_documents')->insert(array_merge($doc, ['path' => 'p4'])));
    });
});

it('rejects duplicate driver phone and national id but allows several null national ids', function () {
    fleetRolledBack(fleetBusiness(), function () {
        fleetDriver(['phone' => '255711', 'national_id' => 'N1']);
        fleetFails(fn () => fleetDriver(['phone' => '255711']));
        fleetFails(fn () => fleetDriver(['national_id' => 'N1']));
        fleetDriver();
        fleetDriver();
    });
});

it('restricts deleting a vehicle with history, and cascades guarantors with the driver', function () {
    fleetRolledBack(fleetBusiness(), function () {
        $t = fleetType();
        $v = fleetVehicle($t);
        $d = fleetDriver();
        DB::table('guarantors')->insert(['driver_id' => $d, 'full_name' => 'G', 'phone' => '255700', 'created_at' => now(), 'updated_at' => now()]);
        fleetAssign($v, $d, ['ends_on' => '2026-02-01']);
        DB::table('vehicle_status_changes')->insert(['vehicle_id' => $v, 'to_status' => 'available', 'created_at' => now()]);

        fleetFails(fn () => DB::table('vehicles')->where('id', $v)->delete());
        fleetFails(fn () => DB::table('vehicle_types')->where('id', $t)->delete());
        fleetFails(fn () => DB::table('drivers')->where('id', $d)->delete());

        DB::table('vehicle_assignments')->delete();
        DB::table('drivers')->where('id', $d)->delete();
        expect(DB::table('guarantors')->count())->toBe(0);
    });
});

it('exposes model constants and relations', function () {
    expect(Vehicle::STATUSES)->toBe(['available', 'assigned', 'maintenance', 'accident', 'stolen', 'disposed'])
        ->and(Vehicle::COUNTED)->toBe(['available', 'assigned', 'maintenance', 'accident'])
        ->and(Driver::STATUSES)->toBe(['active', 'inactive', 'blacklisted'])
        ->and(FleetDocument::OWNER_TYPES)->toBe(['vehicle', 'driver', 'guarantor'])
        ->and(FleetDocument::KINDS_FOR['vehicle'])->toBe(['photo', 'registration_card', 'insurance', 'other']);

    $b = fleetBusiness();
    fleetRolledBack($b, function () {
        $t = fleetType();
        $v = fleetVehicle($t);
        $d = fleetDriver();
        fleetAssign($v, $d);
        $vehicle = Vehicle::find($v);
        expect($vehicle->type->name)->toBe('Motorcycle')
            ->and($vehicle->openAssignment->driver_id)->toBe($d)
            ->and($vehicle->assignments)->toHaveCount(1)
            ->and(Driver::find($d)->openAssignment->vehicle_id)->toBe($v)
            ->and(Driver::find($d)->guarantors)->toHaveCount(0)
            ->and($vehicle->statusChanges)->toHaveCount(0);
    });
});
