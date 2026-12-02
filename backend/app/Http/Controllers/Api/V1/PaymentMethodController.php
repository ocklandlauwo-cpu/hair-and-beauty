<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StorePaymentMethodRequest;
use App\Http\Requests\Api\V1\UpdatePaymentMethodRequest;
use App\Models\PaymentMethod;
use App\Support\Permissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The business's own payment methods (Project 4). Any business user lists the active ones (the
 * POS, deposits); ?all=1 also lists switched-off ones and needs settings.manage (403 otherwise).
 * Writes need settings.manage. There is no delete: a method is switched off instead, and the last
 * active one can't be. RLS and the business scope hide other businesses' methods.
 */
class PaymentMethodController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $all = $request->boolean('all');
        if ($all && ! $request->user()->hasPermission('settings.manage')) {
            return Permissions::deniedResponse('settings.manage');
        }

        $methods = PaymentMethod::ordered()->when(! $all, fn ($q) => $q->active())->get();

        return response()->json(['data' => $methods->map(fn (PaymentMethod $m) => $m->payload())->all()]);
    }

    public function store(StorePaymentMethodRequest $request): JsonResponse
    {
        $data = $this->normalised($request->validated());

        // A code taken meanwhile by a concurrent create gets the next suffix on a retry.
        $method = $this->saving(fn () => PaymentMethod::create([
            'code' => PaymentMethod::codeFor($data['name']),
            'name' => $data['name'],
            'type' => $data['type'],
            'is_active' => $data['is_active'] ?? true,
            'sort_order' => $data['sort_order'] ?? ((int) PaymentMethod::max('sort_order')) + 1,
        ]), retries: 2);

        return response()->json(['data' => $method->payload()], 201);
    }

    public function update(UpdatePaymentMethodRequest $request, PaymentMethod $paymentMethod): JsonResponse
    {
        $data = $this->normalised($request->validated());
        unset($data['code']);

        $refused = $this->saving(function () use ($paymentMethod, $data) {
            if (($data['is_active'] ?? true) === false && $paymentMethod->is_active) {
                // Locked so two concurrent switch-offs can't leave the business with none.
                $active = PaymentMethod::active()->lockForUpdate()->pluck('id');
                if ($active->count() <= 1 && $active->contains($paymentMethod->id)) {
                    return response()->json([
                        'code' => 'last_payment_method',
                        'message' => 'At least one payment method must stay active.',
                    ], 422);
                }
            }

            $paymentMethod->fill($data)->save();

            return null;
        });

        return $refused ?? response()->json(['data' => $paymentMethod->fresh()->payload()]);
    }

    /** is_active as a real bool ("0", 0, "false" are accepted by the boolean rule). */
    private function normalised(array $data): array
    {
        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }

    /** Runs a write; a name taken meanwhile (unique lower(name) index) is a 422, not a 500. */
    private function saving(callable $write, int $retries = 0): mixed
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return DB::transaction($write);
            } catch (UniqueConstraintViolationException $e) {
                if (str_contains($e->getMessage(), 'payment_methods_business_name_unique')) {
                    throw ValidationException::withMessages(['name' => 'A payment method with this name already exists.']);
                }
                if ($attempt >= $retries) {
                    throw $e;
                }
            }
        }
    }
}
