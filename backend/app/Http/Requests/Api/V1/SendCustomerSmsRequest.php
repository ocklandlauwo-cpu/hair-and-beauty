<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SendCustomerSmsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('sms.send');
    }

    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'min:1', 'max:612'],
            'client_ids' => ['required', 'array', 'min:1', 'max:1000'],
            // The exists query runs under RLS, so another business's client is "not found".
            'client_ids.*' => ['required', 'integer', 'distinct', Rule::exists('clients', 'id')],
        ];
    }
}
