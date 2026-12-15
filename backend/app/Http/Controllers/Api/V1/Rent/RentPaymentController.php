<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Rent\StoreRentPaymentRequest;
use App\Http\Requests\Api\V1\Rent\VoidRentPaymentRequest;
use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Rent payments are recorded and voided, never edited or deleted. */
class RentPaymentController extends Controller
{
    public const DUPLICATE_REFERENCE = 'This reference has already been recorded.';

    public const RELATIONS = ['driver:id,full_name', 'agreement:id,vehicle_id', 'agreement.vehicle:id,plate_number', 'recordedBy:id,name'];

    public static function row(RentPayment $p): array
    {
        $vehicle = $p->agreement?->vehicle;

        return [
            'id' => $p->id,
            'rental_agreement_id' => $p->rental_agreement_id,
            'driver' => $p->driver ? ['id' => $p->driver->id, 'full_name' => $p->driver->full_name] : null,
            'vehicle' => $vehicle ? ['id' => $vehicle->id, 'plate_number' => $vehicle->plate_number] : null,
            'amount' => (float) $p->amount,
            'paid_on' => $p->paid_on->toDateString(),
            'payment_method' => $p->payment_method,
            'reference' => $p->reference,
            'notes' => $p->notes,
            'recorded_by' => $p->recordedBy ? ['id' => $p->recordedBy->id, 'name' => $p->recordedBy->name] : null,
            'voided_at' => $p->voided_at?->toIso8601String(),
            'void_reason' => $p->void_reason,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $paged = RentPayment::with(self::RELATIONS)
            ->when($request->query('rental_agreement_id'), fn ($q, $v) => $q->where('rental_agreement_id', (int) $v))
            ->when($request->query('driver_id'), fn ($q, $v) => $q->where('driver_id', (int) $v))
            ->when((string) $request->query('include_voided') !== '1', fn ($q) => $q->whereNull('voided_at'))
            ->orderByDesc('paid_on')->orderByDesc('id')
            ->paginate(50);

        return response()->json([
            'data' => collect($paged->items())->map(fn ($p) => self::row($p))->all(),
            'meta' => [
                'current_page' => $paged->currentPage(),
                'last_page' => $paged->lastPage(),
                'per_page' => $paged->perPage(),
                'total' => $paged->total(),
            ],
        ]);
    }

    public function store(StoreRentPaymentRequest $request): JsonResponse
    {
        $v = $request->validated();

        // Business-scoped (RLS): another business's agreement id is simply not found.
        $agreement = RentalAgreement::find($v['rental_agreement_id']);
        if ($agreement === null) {
            throw ValidationException::withMessages(['rental_agreement_id' => 'The selected agreement is invalid.']);
        }
        if ($v['paid_on'] > Carbon::now(VehicleStatusService::TIMEZONE)->toDateString()) {
            throw ValidationException::withMessages(['paid_on' => 'The payment date cannot be in the future.']);
        }
        if ($v['paid_on'] < $agreement->starts_on->toDateString()) {
            throw ValidationException::withMessages(['paid_on' => 'The payment date cannot be before the rent agreement start ('.$agreement->starts_on->toDateString().').']);
        }

        $reference = $v['reference'] ?? null;
        $taken = fn () => RentPayment::whereNull('voided_at')->whereNotNull('reference')
            ->whereRaw('lower(reference) = lower(?)', [$reference])->exists();
        if ($reference !== null && $taken()) {
            throw ValidationException::withMessages(['reference' => self::DUPLICATE_REFERENCE]);
        }

        try {
            // A savepoint, so a unique-index race leaves the outer transaction usable.
            $payment = DB::transaction(fn () => RentPayment::create([
                'rental_agreement_id' => $agreement->id, 'driver_id' => $agreement->driver_id,
                'amount' => $v['amount'], 'paid_on' => $v['paid_on'], 'payment_method' => $v['payment_method'],
                'reference' => $reference, 'notes' => $v['notes'] ?? null, 'recorded_by' => $request->user()->id,
            ]));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['reference' => self::DUPLICATE_REFERENCE]);
        }

        return response()->json(['data' => self::row($payment->load(self::RELATIONS))], 201);
    }

    public function void(VoidRentPaymentRequest $request, int $payment): JsonResponse
    {
        $p = DB::transaction(function () use ($request, $payment) {
            $p = RentPayment::whereKey($payment)->lockForUpdate()->firstOrFail();
            if ($p->voided_at !== null) {
                throw ValidationException::withMessages(['payment' => 'This payment has already been voided.']);
            }
            $p->update(['voided_at' => now(), 'voided_by' => $request->user()->id, 'void_reason' => $request->validated('reason')]);

            return $p;
        });

        return response()->json(['data' => self::row($p->load(self::RELATIONS))]);
    }
}
