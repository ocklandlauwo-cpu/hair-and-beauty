<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\DriverRequest;
use App\Models\Driver;
use App\Services\Fleet\FleetDocuments;
use App\Support\PhoneNumber;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DriverController extends Controller
{
    private const FIELDS = [
        'full_name', 'phone', 'national_id', 'licence_number', 'licence_class', 'licence_expiry', 'date_of_birth',
        'address', 'emergency_contact_name', 'emergency_contact_phone', 'notes',
    ];

    private function vehicleOf($assignment): ?array
    {
        $v = $assignment?->vehicle;

        return $v ? ['id' => $v->id, 'plate_number' => $v->plate_number] : null;
    }

    private function row(Driver $d): array
    {
        return [
            'id' => $d->id,
            'full_name' => $d->full_name,
            'phone' => $d->phone,
            'status' => $d->status,
            'current_vehicle' => $this->vehicleOf($d->openAssignment),
        ];
    }

    private function detail(Driver $d): array
    {
        $d->loadMissing(['openAssignment.vehicle:id,plate_number']);

        return $this->row($d) + [
            'national_id' => $d->national_id,
            'licence_number' => $d->licence_number,
            'licence_class' => $d->licence_class,
            'licence_expiry' => $d->licence_expiry?->toDateString(),
            'date_of_birth' => $d->date_of_birth?->toDateString(),
            'address' => $d->address,
            'emergency_contact_name' => $d->emergency_contact_name,
            'emergency_contact_phone' => $d->emergency_contact_phone,
            'notes' => $d->notes,
            'created_at' => $d->created_at?->toIso8601String(),
            'portal' => DriverPortalPinController::portal($d),
            'guarantors' => $d->guarantors()->orderBy('id')->get()->map(fn ($g) => GuarantorController::present($g))->all(),
            'assignments' => $d->assignments()->with('vehicle:id,plate_number')->orderByDesc('starts_on')->orderByDesc('id')->get()->map(fn ($a) => [
                'id' => $a->id,
                'vehicle' => $this->vehicleOf($a),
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

    /** Standard validation error on the field, plus the existing record's id at the top level. */
    private function duplicate(string $field, ?int $existingId): ValidationException
    {
        $label = $field === 'phone' ? 'phone number' : 'NIDA number';
        $e = ValidationException::withMessages([$field => "A driver with this {$label} already exists."]);
        $e->response = response()->json([
            'message' => "A driver with this {$label} already exists.",
            'errors' => $e->errors(),
            'existing_driver_id' => $existingId,
        ], 422);

        return $e;
    }

    private function assertNoDuplicate(array $data, ?int $exceptId): void
    {
        foreach (['phone', 'national_id'] as $field) {
            if (($data[$field] ?? null) === null) {
                continue;
            }
            $existing = Driver::where($field, $data[$field])->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->first();
            if ($existing) {
                throw $this->duplicate($field, $existing->id);
            }
        }
    }

    private function fromViolation(UniqueConstraintViolationException $e, array $data, ?int $exceptId): ValidationException
    {
        $field = str_contains($e->getMessage(), 'national_id') ? 'national_id' : 'phone';
        $existing = Driver::where($field, $data[$field] ?? null)->when($exceptId, fn ($q) => $q->where('id', '<>', $exceptId))->first();

        return $this->duplicate($field, $existing?->id);
    }

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $esc = fn (string $s) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);

        $paged = Driver::with(['openAssignment.vehicle:id,plate_number'])
            ->when($search !== '', function ($q) use ($search, $esc) {
                $q->where(function ($w) use ($search, $esc) {
                    $w->whereRaw('lower(full_name) like ?', ['%'.$esc(mb_strtolower($search)).'%']);
                    $digits = preg_replace('/\D+/', '', $search);
                    if ($digits !== '') {
                        $w->orWhere('phone', 'like', '%'.$digits.'%')
                            ->orWhere('phone', 'like', '%'.PhoneNumber::normalize($search).'%');
                    }
                });
            })
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', (string) $v))
            ->orderBy('full_name')->orderBy('id')
            ->paginate(50);

        return response()->json([
            'data' => collect($paged->items())->map(fn (Driver $d) => $this->row($d))->all(),
            'meta' => [
                'current_page' => $paged->currentPage(),
                'last_page' => $paged->lastPage(),
                'per_page' => $paged->perPage(),
                'total' => $paged->total(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(['data' => $this->detail(Driver::findOrFail($id))]);
    }

    public function store(DriverRequest $request): JsonResponse
    {
        $data = $request->safe()->only(self::FIELDS);
        $status = $request->validated('status', 'active');

        try {
            $driver = DB::transaction(function () use ($data, $status) {
                $this->assertNoDuplicate($data, null);

                return Driver::create($data + ['status' => $status]);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw $this->fromViolation($e, $data, null);
        }

        return response()->json(['data' => $this->detail($driver)], 201);
    }

    public function update(DriverRequest $request, int $id): JsonResponse
    {
        Driver::findOrFail($id);
        $data = $request->safe()->only(self::FIELDS);
        $status = $request->validated('status');

        try {
            $driver = DB::transaction(function () use ($id, $data, $status) {
                $driver = Driver::whereKey($id)->lockForUpdate()->firstOrFail();
                $this->assertNoDuplicate($data, $driver->id);

                if ($status !== null && $status !== 'active' && $status !== $driver->status && $driver->openAssignment()->exists()) {
                    throw ValidationException::withMessages(['status' => "End the driver's assignment first."]);
                }

                $driver->update($data + ($status !== null ? ['status' => $status] : []));

                return $driver;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw $this->fromViolation($e, $data, $id);
        }

        return response()->json(['data' => $this->detail($driver->fresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        Driver::findOrFail($id);

        $blocked = DB::transaction(function () use ($id) {
            $driver = Driver::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($driver->assignments()->exists()) {
                return true;
            }

            // Rows now; the files go once this transaction commits.
            foreach ($driver->guarantors()->pluck('id') as $guarantorId) {
                FleetDocuments::deleteFor('guarantor', (int) $guarantorId);
            }
            FleetDocuments::deleteFor('driver', $driver->id);
            $driver->guarantors()->delete();
            $driver->delete();

            return false;
        });

        if ($blocked) {
            return response()->json([
                'code' => 'driver_has_history',
                'message' => 'This driver has been assigned to a vehicle, so cannot be deleted. Mark the driver as inactive instead.',
            ], 422);
        }

        return response()->json(null, 204);
    }
}
