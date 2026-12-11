<?php

namespace App\Http\Requests\Api\V1\Platform;

use Illuminate\Foundation\Http\FormRequest;

/** Editable business details. Not the plan (changed by recording a payment), slug or active flag. */
class UpdateBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'industry' => ['sometimes', 'required', 'string', 'max:50'],
            'contact_phone' => ['sometimes', 'required', 'string', 'max:20'],
            'owner_name' => ['sometimes', 'required', 'string', 'max:150'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tin' => ['sometimes', 'nullable', 'string', 'max:30'],
            // Fixed at creation: sending the current value is harmless, a different one is refused.
            'business_type' => ['sometimes', function (string $attribute, mixed $value, \Closure $fail) {
                if ($value !== $this->route('business')?->business_type) {
                    $fail("The business type can't be changed.");
                }
            }],
        ];
    }
}
