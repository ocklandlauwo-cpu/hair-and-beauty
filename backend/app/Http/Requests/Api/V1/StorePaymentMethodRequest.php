<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ManagesPaymentMethods;
use Illuminate\Foundation\Http\FormRequest;

/** POST /payment-methods: settings.manage. The code is generated from the name, so it is not accepted. */
class StorePaymentMethodRequest extends FormRequest
{
    use ManagesPaymentMethods;

    public function rules(): array
    {
        return [
            'name' => ['required', ...$this->nameRules(null)],
            'type' => ['required', ...$this->typeRules()],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', ...$this->sortOrderRules()],
            'code' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ['code.prohibited' => 'The code is generated from the name.'];
    }
}
