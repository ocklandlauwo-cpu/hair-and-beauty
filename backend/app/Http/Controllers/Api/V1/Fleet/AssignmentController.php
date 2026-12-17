<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\AssignmentRequest;
use App\Http\Requests\Api\V1\Fleet\EndAssignmentRequest;
use App\Http\Requests\Api\V1\Rent\RentTermsRules;
use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Services\Fleet\AssignmentService;
use App\Services\Rent\RentalAgreements;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
            'start_mileage' => $a->start_mileage,
            'start_condition' => $a->start_condition,
            'end_mileage' => $a->end_mileage,
            'end_condition' => $a->end_condition,
        ];
    }

    /** The handover (start) or return (end) fields that were sent: mileage and a trimmed condition. */
    private static function handover(mixed $mileage, mixed $condition, string $when): array
    {
        $out = [];
        if ($mileage !== null) {
            $out["{$when}_mileage"] = (int) $mileage;
        }
        $text = trim((string) $condition);
        if ($text !== '') {
            $out["{$when}_condition"] = $text;
        }

        return $out;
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

    public function store(AssignmentRequest $request, AssignmentService $service, RentalAgreements $rentals): JsonResponse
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

        $rent = $request->validated('rent');
        $startsOn = Carbon::createFromFormat('Y-m-d', $request->validated('starts_on'));

        // The assignment and its rent agreement succeed or fail together.
        $agreement = null;
        $a = DB::transaction(function () use ($service, $rentals, $vehicle, $driver, $startsOn, $rent, $request, &$agreement) {
            $a = $service->assign($vehicle, $driver, $startsOn, $request->user());
            $handover = self::handover($request->validated('start_mileage'), $request->validated('start_condition'), 'start');
            if ($handover !== []) {
                $a->update($handover);
            }
            if ($rent !== null) {
                try {
                    $agreement = $rentals->create(
                        $a, $rent, $rent['starts_on'] ?? $startsOn->toDateString(),
                        (float) ($rent['deposit_amount'] ?? 0), $rent['notes'] ?? null, $request->user(),
                        RentTermsRules::contract($rent),
                    );
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["rent.{$k}" => $m])->all());
                }
            }

            return $a;
        });

        $row = $this->row($a->load(['vehicle:id,plate_number', 'driver:id,full_name']));
        $row['rental_agreement_id'] = $agreement?->id;

        return response()->json(['data' => $row], 201);
    }

    public function end(EndAssignmentRequest $request, AssignmentService $service, int $id): JsonResponse
    {
        $assignment = VehicleAssignment::findOrFail($id);
        $endMileage = $request->validated('end_mileage');
        if ($endMileage !== null && $assignment->start_mileage !== null && (int) $endMileage < $assignment->start_mileage) {
            throw ValidationException::withMessages(['end_mileage' => "The return mileage cannot be below the handover mileage ({$assignment->start_mileage})."]);
        }
        $a = DB::transaction(function () use ($service, $assignment, $request, $endMileage) {
            $a = $service->end($assignment, Carbon::createFromFormat('Y-m-d', $request->validated('ends_on')), trim($request->validated('reason')), $request->user());
            $return = self::handover($endMileage, $request->validated('end_condition'), 'end');
            if ($return !== []) {
                $a->update($return);
            }

            return $a;
        });

        return response()->json(['data' => $this->row($a->load(['vehicle:id,plate_number', 'driver:id,full_name']))]);
    }
}
