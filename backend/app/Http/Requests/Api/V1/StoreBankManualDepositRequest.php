<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreBankManualDepositRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('bank.manage');
    }

    public function rules(): array
    {
        return [
            'amount'       => ['required', 'numeric', 'min:0.01', 'max:9999999999'],
            'deposit_date' => ['required', 'date', 'before_or_equal:today'],
            'reason'       => ['required', 'string', 'max:255'],
        ];
    }
}
