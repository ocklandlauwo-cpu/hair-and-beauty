<?php

namespace App\Http\Requests\Api\V1\Fleet;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

/** Create and update of a guarantor; needs drivers.manage (route middleware). */
class GuarantorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['full_name', 'national_id', 'relationship', 'address', 'occupation', 'notes'] as $k) {
            if (is_string($this->input($k))) {
                $v = trim($this->input($k));
                $merge[$k] = ($v === '' && $k !== 'full_name') ? null : $v;
            }
        }
        if (is_string($this->input('phone'))) {
            $v = trim($this->input('phone'));
            $merge['phone'] = $v === '' ? null : PhoneNumber::normalize($v);
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'regex:/^\d{9,15}$/'],
            'national_id' => ['nullable', 'string', 'max:30'],
            'relationship' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:255'],
            'occupation' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return ['phone.regex' => 'Enter a valid phone number.'];
    }
}
