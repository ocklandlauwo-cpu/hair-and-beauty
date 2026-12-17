<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Fleet\VehicleIncidentController;
use App\Http\Controllers\Api\V1\Rent\RentPaymentController;
use App\Http\Controllers\Api\V1\Rent\RentSuspensionController;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Driver;
use App\Models\DriverPortalToken;
use App\Models\PaymentMethod;
use App\Models\RentalAgreement;
use App\Models\RentPayment;
use App\Models\RentSuspension;
use App\Models\VehicleAssignment;
use App\Models\VehicleIncident;
use App\Services\Fleet\VehicleStatusService;
use App\Services\Rent\RentLedger;
use App\Services\Rent\RentOverview;
use App\Services\Rent\RentSuspensions;
use App\Support\BusinessContext;
use App\Support\PhoneNumber;
use App\Support\Subscription\AccessStatus;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Driver portal (Vehicle V7, SRS FR-15). Login is phone + PIN for one business (by slug); every other
 * endpoint runs behind DriverPortalAuth and reads only the signed-in driver's own records. Requests a
 * driver sends never take effect on their own: pauses are pending suspensions and incidents change no
 * vehicle status.
 */
class DriverPortalController extends Controller
{
    public const WRONG = 'Wrong phone number or PIN.';

    /** Wrong PINs from one address (IP) for one phone before that address is locked out. */
    public const MAX_ATTEMPTS = 5;

    /** Wrong PINs for one driver from all addresses within an hour before the account itself locks. */
    public const ACCOUNT_MAX_ATTEMPTS = 20;

    public const ACCOUNT_LOCK_MINUTES = 60;

    public const LOCK_MINUTES = 15;

    public const NO_VEHICLE = 'You have no vehicle assigned.';

    public const READ_ONLY = 'The business account is read-only. Please contact the office.';

    /** Rolling count of one driver's wrong PINs from all addresses (cleared by a new PIN). */
    public static function accountKey(int $businessId, int $driverId): string
    {
        return 'portal-acct:'.$businessId.'|'.$driverId;
    }

    /** A bcrypt hash of a random value, computed once per process, for constant-time misses. */
    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(32));
    }

    private static function driver(Request $request): Driver
    {
        return $request->attributes->get('portal_driver');
    }

    private static function business(Request $request): Business
    {
        return $request->attributes->get('portal_business');
    }

    private static function today(): string
    {
        return Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
    }

    private static function brand(Business $b): array
    {
        return ['name' => $b->displayName(), 'logo_url' => $b->logoUrl(), 'slug' => $b->slug];
    }

    public function login(Request $request): JsonResponse
    {
        $v = $request->validate([
            'business' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:30'],
            'pin' => ['required', 'string', 'max:20'],
        ]);
        $phone = PhoneNumber::normalize($v['phone']);

        // Per address only: a stranger must not be able to block the driver's own phone.
        $deviceKey = 'portal-lock:'.strtolower($v['business']).'|'.$phone.'|'.$request->ip();
        foreach (['portal-ip:'.$request->ip() => 10, 'portal-phone:'.strtolower($v['business']).'|'.$phone.'|'.$request->ip() => 5] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return response()->json(['message' => 'Too many attempts. Wait a minute and try again.'], 429);
            }
            RateLimiter::hit($key, 60);
        }

        $business = PublicBusinessController::activeBySlug($v['business']);
        if ($business !== null) {
            $business = Business::find($business->id);
        }
        if ($business === null || ($business->business_type ?? 'retail') !== 'vehicle' || $phone === '') {
            throw ValidationException::withMessages(['pin' => self::WRONG]);
        }

        return BusinessContext::run($business, function () use ($business, $phone, $v, $deviceKey) {
            return DB::transaction(function () use ($business, $phone, $v, $deviceKey) {
                $driver = Driver::where('phone', $phone)->lockForUpdate()->first();
                if ($driver === null || ! $driver->portalEnabled()) {
                    // Same work as a real check, so the answer time does not tell which phones exist.
                    Hash::check($v['pin'], self::dummyHash());
                    throw ValidationException::withMessages(['pin' => self::WRONG]);
                }
                // Locked (this address after MAX_ATTEMPTS, or the whole account after ACCOUNT_MAX_ATTEMPTS):
                // the real PIN is never checked and every answer is the same, so guesses during a lock learn
                // nothing (no correct-PIN oracle). Staff see an account lock and a new PIN clears it.
                if ($driver->portal_locked_until?->isFuture() || RateLimiter::tooManyAttempts($deviceKey, self::MAX_ATTEMPTS)) {
                    Hash::check($v['pin'], self::dummyHash());
                    throw ValidationException::withMessages(['pin' => self::WRONG]);
                }
                if (! Hash::check($v['pin'], $driver->portal_pin_hash)) {
                    RateLimiter::hit($deviceKey, self::LOCK_MINUTES * 60);
                    $accountKey = self::accountKey((int) $business->id, (int) $driver->id);
                    RateLimiter::hit($accountKey, self::ACCOUNT_LOCK_MINUTES * 60);
                    $lock = RateLimiter::attempts($accountKey) >= self::ACCOUNT_MAX_ATTEMPTS;
                    if ($lock) {
                        RateLimiter::clear($accountKey);
                    }
                    $driver->forceFill([
                        'portal_failed_attempts' => $lock ? 0 : $driver->portal_failed_attempts + 1,
                        'portal_locked_until' => $lock ? now()->addMinutes(self::ACCOUNT_LOCK_MINUTES) : $driver->portal_locked_until,
                    ])->save();

                    // Committed (not thrown inside the transaction), so the count sticks.
                    return response()->json(['message' => self::WRONG, 'errors' => ['pin' => [self::WRONG]]], 422);
                }

                $driver->forceFill(['portal_failed_attempts' => 0, 'portal_locked_until' => null, 'portal_last_login_at' => now()])->save();
                RateLimiter::clear($deviceKey);
                $plain = Str::random(64);
                DriverPortalToken::create([
                    'business_id' => $business->id, 'driver_id' => $driver->id,
                    'token_hash' => DriverPortalToken::hash($plain), 'expires_at' => now()->addDays(DriverPortalToken::LIFETIME_DAYS),
                ]);

                return response()->json(['data' => [
                    'token' => $plain,
                    'driver' => ['id' => $driver->id, 'full_name' => $driver->full_name],
                    'business' => self::brand($business),
                ]]);
            });
        });
    }

    public function logout(Request $request): JsonResponse
    {
        $request->attributes->get('portal_token')->delete();

        return response()->json(null, 204);
    }

    public function me(Request $request): JsonResponse
    {
        $d = self::driver($request);

        return response()->json(['data' => [
            'driver' => ['id' => $d->id, 'full_name' => $d->full_name, 'phone' => $d->phone],
            'business' => self::brand(self::business($request)),
            'writable' => AccessStatus::for(self::business($request))->isWritable(),
        ]]);
    }

    public function overview(Request $request): JsonResponse
    {
        $d = self::driver($request);
        $today = self::today();
        $agreements = RentalAgreement::with(['vehicle:id,plate_number', 'terms'])->where('driver_id', $d->id)
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'completed' THEN 1 ELSE 2 END")->orderByDesc('starts_on')->get();
        $ledgers = RentLedger::forMany($agreements, $today);
        $pending = RentOverview::pending($agreements->pluck('id')->all());

        return response()->json(['data' => $agreements->map(function (RentalAgreement $a) use ($ledgers, $today, $pending) {
            $l = $ledgers[$a->id];
            $term = RentOverview::currentTerm($a, $today);
            // Next due: the earliest period due today or later; for daily rent after today's, tomorrow's.
            $upcoming = collect($l['periods'])->filter(fn ($p) => $p['due_on'] >= $today)->sortBy('due_on')->first();
            $nextDue = $upcoming ? ['due_on' => $upcoming['due_on'], 'amount' => $upcoming['due'], 'paid' => $upcoming['paid']]
                : ($a->status === 'active' && $term && $term->frequency === 'daily'
                    ? ['due_on' => Carbon::parse($today)->addDay()->toDateString(), 'amount' => (float) $term->amount, 'paid' => 0.0]
                    : null);

            return [
                'id' => $a->id,
                'status' => $a->status,
                'starts_on' => $a->starts_on->toDateString(),
                'ends_on' => $a->ends_on?->toDateString(),
                'vehicle' => $a->vehicle ? ['plate_number' => $a->vehicle->plate_number] : null,
                'rent' => $term ? ['amount' => (float) $term->amount, 'frequency' => $term->frequency, 'due_weekday' => $term->due_weekday, 'due_day' => $term->due_day] : null,
                'totals' => $l['totals'],
                'next_due' => $nextDue,
                'pending' => $pending[$a->id] ?? ['amount' => 0.0, 'count' => 0],
                'kind' => $a->kind,
                'contract' => $a->kind === 'rent_to_own' ? [
                    'total' => $l['totals']['contract_total'], 'remaining' => $l['totals']['remaining'],
                    'paid_off' => $l['totals']['paid_off'], 'expected_payoff_on' => $l['totals']['expected_payoff_on'],
                ] : null,
            ];
        })->all()]);
    }

    private static function ownAgreement(Request $request, int $id): RentalAgreement
    {
        return RentalAgreement::with('terms')->where('driver_id', self::driver($request)->id)->findOrFail($id);
    }

    public function schedule(Request $request, int $agreement): JsonResponse
    {
        $a = self::ownAgreement($request, $agreement);

        return response()->json(['data' => array_reverse(RentLedger::for($a, self::today())['periods'])]);
    }

    public function payments(Request $request): JsonResponse
    {
        $names = PaymentMethod::pluck('name', 'code');
        $page = RentPayment::with(['agreement:id,vehicle_id', 'agreement.vehicle:id,plate_number'])
            ->where('driver_id', self::driver($request)->id)
            ->orderByDesc('paid_on')->orderByDesc('id')->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (RentPayment $p) => [
                'id' => $p->id,
                'amount' => (float) $p->amount,
                'paid_on' => $p->paid_on->toDateString(),
                'method' => $names[$p->payment_method] ?? $p->payment_method,
                'reference' => $p->reference,
                'status' => $p->status,
                'receipt_no' => $p->receipt_no,
                'voided' => $p->voided_at !== null,
                'vehicle' => $p->agreement?->vehicle?->plate_number,
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function receipt(Request $request, int $payment, RentPaymentController $payments): Response
    {
        $own = RentPayment::whereKey($payment)->where('driver_id', self::driver($request)->id)->where('status', 'approved')->exists();
        if (! $own) {
            abort(404);
        }

        return $payments->receipt($payment);
    }

    public function requests(Request $request): JsonResponse
    {
        $d = self::driver($request);
        $agreementIds = RentalAgreement::where('driver_id', $d->id)->pluck('id')->all();

        return response()->json(['data' => [
            // Every pause on the driver's agreements (they change the rent), but the free-text fields only on
            // pauses the driver asked for: staff-entered notes stay in the office.
            'suspensions' => RentSuspension::with(RentSuspensionController::RELATIONS)->whereIn('rental_agreement_id', $agreementIds)
                ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()
                ->map(function ($s) use ($d) {
                    $mine = (int) $s->requested_by_driver_id === $d->id;
                    $fields = ['id', 'reason', 'starts_on', 'ends_on', 'days', 'status', 'created_at'];
                    if ($mine) {
                        array_push($fields, 'notes', 'decision_note', 'cancel_reason');
                    }

                    return array_intersect_key(RentSuspensionController::row($s), array_flip($fields)) + ['from_me' => $mine];
                })->all(),
            // Only what the driver reported: staff-recorded incidents carry office notes.
            'incidents' => VehicleIncident::with(VehicleIncidentController::RELATIONS)
                ->where('reported_by_driver_id', $d->id)
                ->orderByDesc('occurred_on')->orderByDesc('id')->limit(100)->get()
                ->map(fn ($i) => [
                    'id' => $i->id, 'type' => $i->type, 'occurred_on' => $i->occurred_on->toDateString(), 'location' => $i->location,
                    'description' => $i->description, 'status' => $i->status, 'resolution' => $i->resolution,
                    'vehicle' => $i->vehicle?->plate_number, 'from_me' => $i->reported_by_driver_id === $d->id,
                ])->all(),
        ]]);
    }

    private static function assertWritable(Request $request): void
    {
        if (! AccessStatus::for(self::business($request))->isWritable()) {
            abort(response()->json(['message' => self::READ_ONLY], 403));
        }
    }

    public function storeSuspension(Request $request): JsonResponse
    {
        self::assertWritable($request);
        $v = $request->validate([
            'agreement_id' => ['required', 'integer'],
            'reason' => ['required', Rule::in(RentSuspension::REASONS)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on', function ($attr, $value, $fail) use ($request) {
                $start = $request->input('starts_on');
                if (is_string($start) && strtotime($value) > strtotime($start.' +'.RentSuspension::MAX_DAYS.' days')) {
                    $fail('A suspension can be at most '.RentSuspension::MAX_DAYS.' days long.');
                }
            }],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $a = self::ownAgreement($request, (int) $v['agreement_id']);

        $s = RentSuspensions::create($a->id, $v, null, self::driver($request)->id);

        return response()->json(['data' => ['id' => $s->id, 'status' => $s->status]], 201);
    }

    public function storeIncident(Request $request): JsonResponse
    {
        self::assertWritable($request);
        $v = $request->validate([
            'type' => ['required', Rule::in(['accident', 'breakdown', 'theft', 'other'])],
            'occurred_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::today()],
            'location' => ['nullable', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:2000'],
        ], ['occurred_on.before_or_equal' => 'The date cannot be in the future.']);

        $d = self::driver($request);
        $vehicleId = VehicleAssignment::where('driver_id', $d->id)->whereNull('ends_on')->value('vehicle_id');
        if ($vehicleId === null) {
            throw ValidationException::withMessages(['type' => self::NO_VEHICLE]);
        }

        $i = VehicleIncident::create([
            'vehicle_id' => $vehicleId, 'driver_id' => $d->id, 'type' => $v['type'], 'occurred_on' => $v['occurred_on'],
            'location' => $v['location'] ?? null, 'description' => trim($v['description']),
            'insurance_status' => 'none', 'status' => 'open', 'reported_by_driver_id' => $d->id,
        ]);

        return response()->json(['data' => ['id' => $i->id, 'status' => $i->status]], 201);
    }
}
