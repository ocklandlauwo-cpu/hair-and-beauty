<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ManagesPaymentMethods;
use App\Models\PaymentMethod;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /payment-methods/{paymentMethod}: settings.manage. Name, type, is_active and sort_order may
 * change; the code never does (sending the current code is accepted, any other value is a 422).
 * Switching off the last active method is refused in the controller (422 last_payment_method).
 */
class UpdatePaymentMethodRequest extends FormRequest
{
    use ManagesPaymentMethods;

    public function rules(): array
    {
        $method = $this->route('paymentMethod');

        return [
            'name' => ['sometimes', 'required', ...$this->nameRules($method instanceof PaymentMethod ? $method->id : null)],
            'type' => ['sometimes', 'required', ...$this->typeRules()],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', ...$this->sortOrderRules()],
            'code' => ['sometimes', function (string $attribute, mixed $value, \Closure $fail) use ($method) {
                if ($method instanceof PaymentMethod && $value !== $method->code) {
                    $fail("A payment method's code can't be changed.");
                }
            }],
        ];
    }
}
