<?php

namespace App\Http\Requests\Api\V1\Platform;

use App\Support\PhoneNumber;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/** Editable business details. Not the plan (changed by recording a payment), slug or active flag. */
class UpdateBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Contact phone stored like every other phone (255XXXXXXXXX). */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('contact_phone')) && trim($this->input('contact_phone')) !== '') {
            $this->merge(['contact_phone' => PhoneNumber::normalize($this->input('contact_phone'))]);
        }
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
        ];
    }

    /**
     * The type is fixed at creation. Checked after validation so null and "" count too (a rule
     * closure is skipped for empty values), and it is not a rule, so validated() never carries it.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->exists('business_type') && $this->input('business_type') !== $this->route('business')?->business_type) {
                $validator->errors()->add('business_type', "The business type can't be changed.");
            }
        }];
    }
}
