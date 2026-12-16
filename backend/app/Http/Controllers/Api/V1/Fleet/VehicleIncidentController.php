<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehicleIncident;
use App\Services\Fleet\VehicleStatusService;
use App\Support\Permissions;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Vehicle incidents (V5): listed with fleet.view; recorded, updated and resolved with fleet.incidents.
 * A repossession also needs fleet.manage and an authorisation reference (SRS FR-12). Recording can set
 * the vehicle's status (accident, stolen, maintenance) through VehicleStatusService, in one transaction;
 * that also needs fleet.manage (the permission of the status endpoint).
 */
class VehicleIncidentController extends Controller
{
    public const RELATIONS = ['vehicle:id,plate_number,status', 'driver:id,full_name', 'reportedBy:id,name', 'reportedByDriver:id,full_name', 'resolvedBy:id,name'];

    public static function row(VehicleIncident $i): array
    {
        $user = fn ($u) => $u ? ['id' => $u->id, 'name' => $u->name] : null;

        return [
            'id' => $i->id,
            'vehicle' => $i->vehicle ? ['id' => $i->vehicle->id, 'plate_number' => $i->vehicle->plate_number, 'status' => $i->vehicle->status] : null,
            'driver' => $i->driver ? ['id' => $i->driver->id, 'full_name' => $i->driver->full_name] : null,
            'type' => $i->type,
            'occurred_on' => $i->occurred_on->toDateString(),
            'location' => $i->location,
            'description' => $i->description,
            'police_reference' => $i->police_reference,
            'authorization_reference' => $i->authorization_reference,
            'estimated_loss' => $i->estimated_loss === null ? null : (float) $i->estimated_loss,
            'insurance_claim_reference' => $i->insurance_claim_reference,
            'insurance_status' => $i->insurance_status,
            'insurance_amount' => $i->insurance_amount === null ? null : (float) $i->insurance_amount,
            'status' => $i->status,
            'resolution' => $i->resolution,
            'resolved_on' => $i->resolved_on?->toDateString(),
            'resolved_by' => $user($i->resolvedBy),
            'reported_by' => $user($i->reportedBy),
            'reported_by_driver' => $i->reportedByDriver ? ['id' => $i->reportedByDriver->id, 'full_name' => $i->reportedByDriver->full_name] : null,
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }

    private static function today(): string
    {
        return Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
    }

    /** Rules of the editable detail fields (shared by store and update). */
    private static function detailRules(): array
    {
        return [
            'location' => ['nullable', 'string', 'max:200'],
            'description' => ['sometimes', 'required', 'string', 'max:2000'],
            'police_reference' => ['nullable', 'string', 'max:100'],
            'estimated_loss' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
            'insurance_claim_reference' => ['nullable', 'string', 'max:100'],
            'insurance_status' => ['sometimes', 'required', Rule::in(VehicleIncident::INSURANCE_STATUSES)],
            'insurance_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'vehicle_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['open', 'resolved'])],
            'type' => ['nullable', Rule::in(VehicleIncident::TYPES)],
        ]);
        $paged = VehicleIncident::with(self::RELATIONS)
            ->when($f['vehicle_id'] ?? null, fn ($q, $v) => $q->where('vehicle_id', (int) $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->orderByDesc('occurred_on')->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($paged->items())->map(fn ($i) => self::row($i))->all(),
            'meta' => [
                'current_page' => $paged->currentPage(), 'last_page' => $paged->lastPage(),
                'per_page' => $paged->perPage(), 'total' => $paged->total(),
            ],
        ]);
    }

    public function store(Request $request, VehicleStatusService $statuses): JsonResponse
    {
        $user = $request->user();
        $v = $request->validate(self::detailRules() + [
            'vehicle_id' => ['required', 'integer'],
            'driver_id' => ['nullable', 'integer'],
            'type' => ['required', Rule::in(VehicleIncident::TYPES)],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
            'description' => ['required', 'string', 'max:2000'],
            'authorization_reference' => ['nullable', 'required_if:type,repossession', 'string', 'max:200'],
            'set_vehicle_status' => ['sometimes', 'boolean'],
        ], [
            'occurred_on.before_or_equal' => 'The date cannot be in the future.',
            'authorization_reference.required_if' => 'A repossession needs the legal authorisation reference.',
        ]);

        // Changing a vehicle's status (which for stolen also ends the assignment and rent) needs fleet.manage,
        // like the status endpoint itself; so does a repossession.
        $wantsStatus = ($v['set_vehicle_status'] ?? false) && isset(VehicleIncident::VEHICLE_STATUS[$v['type']]);
        if (($v['type'] === 'repossession' || $wantsStatus) && ! $user->hasPermission('fleet.manage')) {
            return Permissions::deniedResponse('fleet.manage');
        }

        $vehicle = Vehicle::find($v['vehicle_id']);
        if ($vehicle === null) {
            throw ValidationException::withMessages(['vehicle_id' => 'The selected vehicle is invalid.']);
        }
        $driverId = $v['driver_id'] ?? null;
        if ($driverId !== null && ! Driver::whereKey($driverId)->exists()) {
            throw ValidationException::withMessages(['driver_id' => 'The selected driver is invalid.']);
        }
        if ($driverId === null) {
            // The driver who had the vehicle on that day, if any.
            $driverId = VehicleAssignment::where('vehicle_id', $vehicle->id)
                ->where('starts_on', '<=', $v['occurred_on'])
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $v['occurred_on']))
                ->orderByDesc('starts_on')->value('driver_id');
        }

        $incident = DB::transaction(function () use ($v, $vehicle, $driverId, $user, $statuses) {
            $incident = VehicleIncident::create([
                'vehicle_id' => $vehicle->id, 'driver_id' => $driverId, 'type' => $v['type'],
                'occurred_on' => $v['occurred_on'], 'location' => $v['location'] ?? null, 'description' => trim($v['description']),
                'police_reference' => $v['police_reference'] ?? null, 'authorization_reference' => $v['authorization_reference'] ?? null,
                'estimated_loss' => $v['estimated_loss'] ?? null, 'insurance_claim_reference' => $v['insurance_claim_reference'] ?? null,
                'insurance_status' => $v['insurance_status'] ?? 'none', 'insurance_amount' => $v['insurance_amount'] ?? null,
                'status' => 'open', 'reported_by' => $user->id,
            ]);

            $to = VehicleIncident::VEHICLE_STATUS[$v['type']] ?? null;
            if (($v['set_vehicle_status'] ?? false) && $to !== null) {
                $statuses->change($vehicle, $to, 'Incident: '.$v['type'], $user);
            }

            return $incident;
        });

        return response()->json(['data' => self::row($incident->load(self::RELATIONS))], 201);
    }

    public function update(Request $request, int $incident): JsonResponse
    {
        $v = $request->validate(self::detailRules());
        $i = VehicleIncident::findOrFail($incident);
        if ($i->status === 'resolved') {
            throw ValidationException::withMessages(['incident' => 'A resolved incident cannot be changed.']);
        }
        if (array_key_exists('description', $v)) {
            $v['description'] = trim($v['description']);
        }
        $i->update($v);

        return response()->json(['data' => self::row($i->fresh()->load(self::RELATIONS))]);
    }

    public function resolve(Request $request, int $incident): JsonResponse
    {
        $v = $request->validate([
            'resolution' => ['required', 'string', 'max:2000'],
            'resolved_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
        ], ['resolved_on.before_or_equal' => 'The date cannot be in the future.']);

        $i = DB::transaction(function () use ($incident, $v, $request) {
            $i = VehicleIncident::whereKey($incident)->lockForUpdate()->firstOrFail();
            if ($i->status === 'resolved') {
                throw ValidationException::withMessages(['incident' => 'This incident is already resolved.']);
            }
            if ($v['resolved_on'] < $i->occurred_on->toDateString()) {
                throw ValidationException::withMessages(['resolved_on' => 'The date cannot be before the incident ('.$i->occurred_on->toDateString().').']);
            }
            $i->update(['status' => 'resolved', 'resolution' => trim($v['resolution']), 'resolved_on' => $v['resolved_on'], 'resolved_by' => $request->user()->id]);

            return $i;
        });

        return response()->json(['data' => self::row($i->load(self::RELATIONS))]);
    }
}
