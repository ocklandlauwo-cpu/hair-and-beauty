<?php

namespace App\Http\Requests\Api\V1\Fleet;

use App\Models\Driver;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

/** Create (POST) and update (PUT) of a driver; both need drivers.manage (route middleware). Phone/NIDA uniqueness is checked by the controller. */
class DriverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['full_name', 'national_id', 'licence_number', 'licence_class', 'address', 'emergency_contact_name', 'notes'] as $k) {
            if (is_string($this->input($k))) {
                $v = trim($this->input($k));
                $merge[$k] = ($v === '' && $k !== 'full_name') ? null : $v;
            }
        }
        foreach (['phone', 'emergency_contact_phone'] as $k) {
            if (is_string($this->input($k))) {
                $v = trim($this->input($k));
                $merge[$k] = $v === '' ? null : PhoneNumber::normalize($v);
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'regex:/^\d{9,15}$/'],
            'national_id' => ['nullable', 'string', 'max:30'],
            'licence_number' => ['nullable', 'string', 'max:40'],
            'licence_class' => ['nullable', 'string', 'max:20'],
            'licence_expiry' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date', 'before_or_equal:today'],
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'regex:/^\d{9,15}$/'],
            'status' => ['sometimes', 'string', 'in:'.implode(',', Driver::STATUSES)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid phone number.',
            'emergency_contact_phone.regex' => 'Enter a valid phone number.',
        ];
    }
}
