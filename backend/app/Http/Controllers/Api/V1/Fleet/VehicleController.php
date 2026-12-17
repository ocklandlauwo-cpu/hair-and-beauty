<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Api\V1\Fleet\Concerns\MapsVehicleUniqueViolations;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\VehicleRequest;
use App\Models\Vehicle;
use App\Models\VehicleStatusChange;
use App\Services\Fleet\FleetDocuments;
use App\Services\Rent\RentOverview;
use App\Support\Permissions;
use App\Support\PlateNumber;
use App\Support\Subscription\Entitlements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VehicleController extends Controller
{
    use MapsVehicleUniqueViolations;

    private const FIELDS = ['vehicle_type_id', 'plate_number', 'make', 'model', 'year', 'colour', 'chassis_number', 'engine_number', 'purchase_date', 'purchase_cost', 'notes'];

    private function row(Vehicle $v): array
    {
        $driver = $v->openAssignment?->driver;

        return [
            'id' => $v->id,
            'plate_number' => $v->plate_number,
            'type' => $v->type ? ['id' => $v->type->id, 'name' => $v->type->name] : null,
            'make' => $v->make,
            'model' => $v->model,
            'status' => $v->status,
            'current_driver' => $driver ? ['id' => $driver->id, 'full_name' => $driver->full_name] : null,
        ];
    }

    private function detail(Vehicle $v): array
    {
        $v->loadMissing(['type', 'openAssignment.driver']);

        return $this->row($v) + [
            'vehicle_type_id' => $v->vehicle_type_id,
            'year' => $v->year,
            'colour' => $v->colour,
            'chassis_number' => $v->chassis_number,
            'engine_number' => $v->engine_number,
            'purchase_date' => $v->purchase_date?->toDateString(),
            'purchase_cost' => $v->purchase_cost,
            'notes' => $v->notes,
            'created_at' => $v->created_at?->toIso8601String(),
            'status_changes' => $v->statusChanges()->with('changedBy:id,name')->orderByDesc('id')->get()->map(fn (VehicleStatusChange $c) => [
                'id' => $c->id,
                'from_status' => $c->from_status,
                'to_status' => $c->to_status,
                'reason' => $c->reason,
                'changed_by' => $c->changedBy ? ['id' => $c->changedBy->id, 'name' => $c->changedBy->name] : null,
                'created_at' => $c->created_at?->toIso8601String(),
            ])->all(),
            'assignments' => $v->assignments()->with('driver:id,full_name')->orderByDesc('starts_on')->orderByDesc('id')->get()->map(fn ($a) => [
                'id' => $a->id,
                'driver' => $a->driver ? ['id' => $a->driver->id, 'full_name' => $a->driver->full_name] : null,
                'starts_on' => $a->starts_on?->toDateString(),
                'ends_on' => $a->ends_on?->toDateString(),
                'end_reason' => $a->end_reason,
                'start_mileage' => $a->start_mileage,
                'start_condition' => $a->start_condition,
                'end_mileage' => $a->end_mileage,
                'end_condition' => $a->end_condition,
            ])->all(),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $paged = Vehicle::with(['type:id,name', 'openAssignment.driver:id,full_name'])
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search)).'%';
                $plate = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], PlateNumber::normalize($search)).'%';
                $q->where(fn ($w) => $w->where('plate_number', 'like', $plate)
                    ->orWhereRaw('lower(make) like ?', [$like])
                    ->orWhereRaw('lower(model) like ?', [$like]));
            })
            ->when($request->query('type_id'), fn ($q, $v) => $q->where('vehicle_type_id', (int) $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', (string) $v))
            ->orderBy('plate_number')
            ->paginate(50);

        return response()->json([
            'data' => collect($paged->items())->map(fn (Vehicle $v) => $this->row($v))->all(),
            'meta' => [
                'current_page' => $paged->currentPage(),
                'last_page' => $paged->lastPage(),
                'per_page' => $paged->perPage(),
                'total' => $paged->total(),
            ],
        ]);
    }

    public function summary(Request $request, RentOverview $overview): JsonResponse
    {
        $counts = Vehicle::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        $byStatus = [];
        foreach (Vehicle::STATUSES as $s) {
            $byStatus[$s] = (int) ($counts[$s] ?? 0);
        }

        $without = Vehicle::whereIn('status', Vehicle::COUNTED)
            ->whereDoesntHave('openAssignment')->count();

        return response()->json(['data' => [
            'by_status' => $byStatus,
            'without_driver' => $without,
            'limit' => Entitlements::forUser($request->user())?->limit('vehicles'),
            'rent' => Permissions::has($request->user(), 'rent.view') ? $overview->summary() : null,
            'reminders_due' => count(FleetReminderController::due()),
        ]]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => $this->detail(Vehicle::findOrFail($id))]);
    }

    public function store(VehicleRequest $request): JsonResponse
    {
        $user = $request->user();

        try {
            $vehicle = DB::transaction(function () use ($request, $user) {
                Entitlements::forUser($user)?->lockAndAssertCanAdd('vehicles');

                $vehicle = Vehicle::create($request->safe()->only(self::FIELDS) + ['status' => 'available', 'created_by' => $user->id]);
                VehicleStatusChange::create([
                    'vehicle_id' => $vehicle->id, 'from_status' => null, 'to_status' => 'available', 'changed_by' => $user->id,
                ]);

                return $vehicle;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw $this->vehicleUniqueViolation($e);
        }

        return response()->json(['data' => $this->detail($vehicle)], 201);
    }

    public function update(VehicleRequest $request, int $id): JsonResponse
    {
        $vehicle = Vehicle::findOrFail($id);

        try {
            $vehicle->update($request->safe()->only(self::FIELDS));
        } catch (UniqueConstraintViolationException $e) {
            throw $this->vehicleUniqueViolation($e);
        }

        return response()->json(['data' => $this->detail($vehicle->fresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        $vehicle = Vehicle::findOrFail($id);

        if ($vehicle->assignments()->exists()) {
            return response()->json([
                'code' => 'vehicle_has_history',
                'message' => 'This vehicle has been assigned to a driver, so it cannot be deleted. Mark it as disposed instead.',
            ], 422);
        }

        DB::transaction(function () use ($vehicle) {
            // Rows now; the files go once this transaction commits.
            FleetDocuments::deleteFor('vehicle', $vehicle->id);
            VehicleStatusChange::where('vehicle_id', $vehicle->id)->delete();
            $vehicle->delete();
        });

        return response()->json(null, 204);
    }
}
