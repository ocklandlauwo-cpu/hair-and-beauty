<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Rent\StoreRentPaymentRequest;
use App\Http\Requests\Api\V1\Rent\VoidRentPaymentRequest;
use App\Models\Business;
use App\Models\PaymentMethod;
use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Services\BusinessLogo;
use App\Services\Fleet\VehicleStatusService;
use App\Services\Rent\RentPayments;
use App\Services\Rent\RentPaymentSms;
use App\Services\Rent\RentReconciliations;
use App\Support\BusinessContext;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rent payments are recorded, approved or rejected, and voided (reversed); never edited or deleted.
 * A payment recorded by a user holding payments.approve is approved at once; others wait as pending.
 * Approval gives a receipt number and texts the driver (after commit, best-effort).
 */
class RentPaymentController extends Controller
{
    public const DUPLICATE_REFERENCE = 'This reference has already been recorded.';

    public const REJECTED_NOT_VOIDABLE = 'A rejected payment cannot be voided.';

    public const RELATIONS = [
        'driver:id,full_name', 'agreement:id,vehicle_id', 'agreement.vehicle:id,plate_number',
        'recordedBy:id,name', 'approvedBy:id,name', 'rejectedBy:id,name', 'latestSms',
    ];

    public static function row(RentPayment $p): array
    {
        $vehicle = $p->agreement?->vehicle;
        $user = fn ($u) => $u ? ['id' => $u->id, 'name' => $u->name] : null;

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
            'status' => $p->status,
            'receipt_no' => $p->receipt_no,
            'recorded_by' => $user($p->recordedBy),
            'approved_by' => $user($p->approvedBy),
            'approved_at' => $p->approved_at?->toIso8601String(),
            'rejected_by' => $user($p->rejectedBy),
            'rejected_at' => $p->rejected_at?->toIso8601String(),
            'reject_reason' => $p->reject_reason,
            'arrears_after' => $p->arrears_after === null ? null : (float) $p->arrears_after,
            'credit_after' => $p->credit_after === null ? null : (float) $p->credit_after,
            'sms' => $p->latestSms ? ['status' => $p->latestSms->status, 'error' => $p->latestSms->error] : null,
            'voided_at' => $p->voided_at?->toIso8601String(),
            'void_reason' => $p->void_reason,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['sometimes', 'nullable', Rule::in(RentPayment::STATUSES)]]);

        $paged = RentPayment::with(self::RELATIONS)
            ->when($request->query('rental_agreement_id'), fn ($q, $v) => $q->where('rental_agreement_id', (int) $v))
            ->when($request->query('driver_id'), fn ($q, $v) => $q->where('driver_id', (int) $v))
            ->when($request->query('status'), fn ($q, $v) => $q->where('status', $v))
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

    public function store(StoreRentPaymentRequest $request, RentPaymentSms $sms): JsonResponse
    {
        $v = $request->validated();
        $user = $request->user();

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
        $taken = fn () => RentPayment::whereNull('voided_at')->where('status', '<>', 'rejected')->whereNotNull('reference')
            ->whereRaw('lower(reference) = lower(?)', [$reference])->exists();
        if ($reference !== null && $taken()) {
            throw ValidationException::withMessages(['reference' => self::DUPLICATE_REFERENCE]);
        }

        try {
            // A savepoint, so a unique-index race leaves the outer transaction usable.
            $payment = DB::transaction(function () use ($agreement, $v, $reference, $user) {
                RentReconciliations::assertOpen($v['paid_on']);

                return RentPayment::create([
                    'rental_agreement_id' => $agreement->id, 'driver_id' => $agreement->driver_id,
                    'amount' => $v['amount'], 'paid_on' => $v['paid_on'], 'payment_method' => $v['payment_method'],
                    'reference' => $reference, 'notes' => $v['notes'] ?? null, 'recorded_by' => $user->id,
                    'status' => 'pending',
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['reference' => self::DUPLICATE_REFERENCE]);
        }

        $notice = null;
        if ($user->hasPermission('payments.approve')) {
            $payment = RentPayments::approve($payment->id, $user);
            $notice = $sms->send($payment, $user)['message'];
        }

        return response()->json([
            'data' => self::row($payment->fresh()->load(self::RELATIONS)),
            'sms_notice' => $notice,
        ], 201);
    }

    public function approve(Request $request, int $payment, RentPaymentSms $sms): JsonResponse
    {
        $p = RentPayments::approve($payment, $request->user());
        $notice = $sms->send($p, $request->user())['message'];

        return response()->json(['data' => self::row($p->fresh()->load(self::RELATIONS)), 'sms_notice' => $notice]);
    }

    public function reject(VoidRentPaymentRequest $request, int $payment): JsonResponse
    {
        $p = RentPayments::reject($payment, $request->user(), $request->validated('reason'));

        return response()->json(['data' => self::row($p->load(self::RELATIONS))]);
    }

    /** Sends the payment SMS again (e.g. after a failure or a top-up). */
    public function resendSms(Request $request, int $payment, RentPaymentSms $sms): JsonResponse
    {
        $p = RentPayment::findOrFail($payment);
        if ($p->status !== 'approved' || $p->voided_at !== null) {
            throw ValidationException::withMessages(['payment' => 'Only an approved payment that is not voided can be texted.']);
        }
        if (! RentPaymentSms::enabledFor(Business::findOrFail(BusinessContext::id()))) {
            throw ValidationException::withMessages(['payment' => 'Payment SMS is turned off in Business Settings.']);
        }

        $result = $sms->send($p, $request->user());

        return response()->json(['data' => self::row($p->fresh()->load(self::RELATIONS)), 'sms_notice' => $result['message']]);
    }

    /** The receipt of an approved payment as a PDF (marked REVERSED once voided). */
    public function receipt(int $payment): Response
    {
        $p = RentPayment::with(self::RELATIONS)->where('status', 'approved')->findOrFail($payment);
        $business = Business::findOrFail(BusinessContext::id());

        $data = [
            'p' => $p,
            'brandName' => $business->displayName(),
            'brandLogo' => BusinessLogo::pdfDataUri($business),
            'method' => PaymentMethod::where('code', $p->payment_method)->value('name') ?? $p->payment_method,
            'timezone' => VehicleStatusService::TIMEZONE,
            'printedAt' => Carbon::now(VehicleStatusService::TIMEZONE)->format('d/m/Y H:i'),
        ];

        $render = fn (array $d) => Pdf::loadView('rent.receipt', $d)->setPaper('a5', 'portrait')->output();
        try {
            $bytes = $render($data);
        } catch (\Throwable $e) {
            if (empty($data['brandLogo'])) {
                throw $e;
            }
            report($e);
            $bytes = $render(['brandLogo' => null] + $data);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="receipt-'.$p->receipt_no.'.pdf"',
        ]);
    }

    public function void(VoidRentPaymentRequest $request, int $payment): JsonResponse
    {
        $p = DB::transaction(function () use ($request, $payment) {
            $p = RentPayment::whereKey($payment)->lockForUpdate()->firstOrFail();
            if ($p->voided_at !== null) {
                throw ValidationException::withMessages(['payment' => 'This payment has already been voided.']);
            }
            if ($p->status === 'rejected') {
                throw ValidationException::withMessages(['payment' => self::REJECTED_NOT_VOIDABLE]);
            }
            RentReconciliations::assertOpen($p->paid_on->toDateString(), 'payment');
            $p->update(['voided_at' => now(), 'voided_by' => $request->user()->id, 'void_reason' => $request->validated('reason')]);

            return $p;
        });

        return response()->json(['data' => self::row($p->load(self::RELATIONS))]);
    }
}
