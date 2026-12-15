<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\PaymentMethod;
use App\Models\Vehicle;
use App\Models\VehicleAssignment;
use App\Models\VehicleExpense;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Vehicle expenses (V5): listed with fleet.view, recorded and voided with fleet.expenses; never edited or deleted. */
class VehicleExpenseController extends Controller
{
    private const RELATIONS = ['vehicle:id,plate_number', 'driver:id,full_name', 'recordedBy:id,name'];

    public static function row(VehicleExpense $e): array
    {
        return [
            'id' => $e->id,
            'vehicle' => $e->vehicle ? ['id' => $e->vehicle->id, 'plate_number' => $e->vehicle->plate_number] : null,
            'category' => $e->category,
            'amount' => (float) $e->amount,
            'spent_on' => $e->spent_on->toDateString(),
            'borne_by' => $e->borne_by,
            'driver' => $e->driver ? ['id' => $e->driver->id, 'full_name' => $e->driver->full_name] : null,
            'payment_method' => $e->payment_method,
            'reference' => $e->reference,
            'description' => $e->description,
            'recorded_by' => $e->recordedBy ? ['id' => $e->recordedBy->id, 'name' => $e->recordedBy->name] : null,
            'voided_at' => $e->voided_at?->toIso8601String(),
            'void_reason' => $e->void_reason,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'vehicle_id' => ['nullable', 'integer'],
            'category' => ['nullable', Rule::in(VehicleExpense::CATEGORIES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'include_voided' => ['nullable', 'in:0,1'],
        ]);
        $filtered = fn (): Builder => VehicleExpense::query()
            ->when($f['vehicle_id'] ?? null, fn ($q, $v) => $q->where('vehicle_id', (int) $v))
            ->when($f['category'] ?? null, fn ($q, $v) => $q->where('category', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('spent_on', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('spent_on', '<=', $v));

        $paged = $filtered()->with(self::RELATIONS)
            ->when(($f['include_voided'] ?? '0') !== '1', fn ($q) => $q->whereNull('voided_at'))
            ->orderByDesc('spent_on')->orderByDesc('id')->paginate(50);

        $byCategory = $filtered()->whereNull('voided_at')
            ->groupBy('category')->selectRaw('category, SUM(amount) AS total, COUNT(*) AS n')
            ->orderByDesc('total')->get()
            ->map(fn ($r) => ['category' => $r->category, 'amount' => (float) $r->total, 'count' => (int) $r->n])->all();

        return response()->json([
            'data' => collect($paged->items())->map(fn ($e) => self::row($e))->all(),
            'meta' => [
                'current_page' => $paged->currentPage(), 'last_page' => $paged->lastPage(),
                'per_page' => $paged->perPage(), 'total' => $paged->total(),
            ],
            'totals' => ['amount' => array_sum(array_column($byCategory, 'amount')), 'by_category' => $byCategory],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $today = Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
        $v = $request->validate([
            'vehicle_id' => ['nullable', 'integer'],
            'category' => ['required', Rule::in(VehicleExpense::CATEGORIES)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999999999999', 'decimal:0,2'],
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'borne_by' => ['nullable', Rule::in(VehicleExpense::BORNE_BY)],
            'driver_id' => ['nullable', 'integer'],
            'payment_method' => ['nullable', 'string', 'max:50'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:500'],
        ], ['spent_on.before_or_equal' => 'The date cannot be in the future.']);

        // Business-scoped (RLS): another business's vehicle or driver is simply not found.
        if (($v['vehicle_id'] ?? null) !== null && ! Vehicle::whereKey($v['vehicle_id'])->exists()) {
            throw ValidationException::withMessages(['vehicle_id' => 'The selected vehicle is invalid.']);
        }
        if (($v['driver_id'] ?? null) !== null && ! Driver::whereKey($v['driver_id'])->exists()) {
            throw ValidationException::withMessages(['driver_id' => 'The selected driver is invalid.']);
        }
        if (($v['payment_method'] ?? null) !== null && ! PaymentMethod::where('code', $v['payment_method'])->exists()) {
            throw ValidationException::withMessages(['payment_method' => 'The selected payment method is invalid.']);
        }

        $borneBy = $v['borne_by'] ?? 'business';
        $driverId = $v['driver_id'] ?? null;
        if ($borneBy === 'driver' && $driverId === null && ($v['vehicle_id'] ?? null) !== null) {
            $driverId = VehicleAssignment::where('vehicle_id', $v['vehicle_id'])->whereNull('ends_on')->value('driver_id');
        }

        $e = VehicleExpense::create([
            'vehicle_id' => $v['vehicle_id'] ?? null, 'category' => $v['category'], 'amount' => $v['amount'],
            'spent_on' => $v['spent_on'], 'borne_by' => $borneBy, 'driver_id' => $driverId,
            'payment_method' => $v['payment_method'] ?? null, 'reference' => isset($v['reference']) ? trim($v['reference']) ?: null : null,
            'description' => trim($v['description']), 'recorded_by' => $request->user()->id,
        ]);

        return response()->json(['data' => self::row($e->load(self::RELATIONS))], 201);
    }

    public function void(Request $request, int $expense): JsonResponse
    {
        $reason = $request->validate(['reason' => ['required', 'string', 'max:500']])['reason'];

        $e = DB::transaction(function () use ($expense, $reason, $request) {
            $e = VehicleExpense::whereKey($expense)->lockForUpdate()->firstOrFail();
            if ($e->voided_at !== null) {
                throw ValidationException::withMessages(['expense' => 'This expense has already been voided.']);
            }
            $e->update(['voided_at' => now(), 'voided_by' => $request->user()->id, 'void_reason' => $reason]);

            return $e;
        });

        return response()->json(['data' => self::row($e->load(self::RELATIONS))]);
    }
}
