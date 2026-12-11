<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\AssignmentRequest;
use App\Http\Requests\Api\V1\Fleet\EndAssignmentRequest;
use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Fleet\AssignmentService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssignmentController extends Controller
{
    private function row(VehicleAssignment $a): array
    {
        return [
            'id' => $a->id,
            'vehicle' => $a->vehicle ? ['id' => $a->vehicle->id, 'plate_number' => $a->vehicle->plate_number] : null,
            'driver' => $a->driver ? ['id' => $a->driver->id, 'full_name' => $a->driver->full_name] : null,
            'starts_on' => $a->starts_on?->toDateString(),
            'ends_on' => $a->ends_on?->toDateString(),
            'end_reason' => $a->end_reason,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $open = $request->query('open');

        $paged = VehicleAssignment::with(['vehicle:id,plate_number', 'driver:id,full_name'])
            ->when($open !== null && $open !== '', fn ($q) => (string) $open === '1' ? $q->whereNull('ends_on') : $q->whereNotNull('ends_on'))
            ->when($request->query('vehicle_id'), fn ($q, $v) => $q->where('vehicle_id', (int) $v))
            ->when($request->query('driver_id'), fn ($q, $v) => $q->where('driver_id', (int) $v))
            ->orderByDesc('starts_on')->orderByDesc('id')
            ->paginate(50);

        return response()->json([
            'data' => collect($paged->items())->map(fn ($a) => $this->row($a))->all(),
            'meta' => [
                'current_page' => $paged->currentPage(),
                'last_page' => $paged->lastPage(),
                'per_page' => $paged->perPage(),
                'total' => $paged->total(),
            ],
        ]);
    }

    public function store(AssignmentRequest $request, AssignmentService $service): JsonResponse
    {
        // Business-scoped lookups: another business's ids are simply not found.
        $vehicle = Vehicle::find($request->validated('vehicle_id'));
        $driver = Driver::find($request->validated('driver_id'));
        $errors = [];
        if (! $vehicle) {
            $errors['vehicle_id'] = ['The selected vehicle is invalid.'];
        }
        if (! $driver) {
            $errors['driver_id'] = ['The selected driver is invalid.'];
        }
        if ($errors) {
            return response()->json(['message' => reset($errors)[0], 'errors' => $errors], 422);
        }

        $a = $service->assign($vehicle, $driver, Carbon::createFromFormat('Y-m-d', $request->validated('starts_on')), $request->user());

        return response()->json(['data' => $this->row($a->load(['vehicle:id,plate_number', 'driver:id,full_name']))], 201);
    }

    public function end(EndAssignmentRequest $request, AssignmentService $service, int $id): JsonResponse
    {
        $assignment = VehicleAssignment::findOrFail($id);
        $a = $service->end($assignment, Carbon::createFromFormat('Y-m-d', $request->validated('ends_on')), trim($request->validated('reason')), $request->user());

        return response()->json(['data' => $this->row($a->load(['vehicle:id,plate_number', 'driver:id,full_name']))]);
    }
}
