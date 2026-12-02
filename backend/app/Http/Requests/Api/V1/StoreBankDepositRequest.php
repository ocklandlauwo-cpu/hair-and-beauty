<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BankDeposit;
use App\Rules\ActivePaymentMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBankDepositRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('bank.manage');
    }

    public function rules(): array
    {
        return [
            'location_id'    => ['required', 'integer', Rule::exists('locations', 'id')->where('type', 'shop')],
            'deposit_date'   => ['required', 'date', 'before_or_equal:today'],
            // A deposit channel is an active payment method code of the business, or saloon.
            'channel'        => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if ($value !== BankDeposit::SALOON_CHANNEL) {
                    (new ActivePaymentMethod)->validate($attribute, $value, $fail);
                }
            }],
            'slip_reference' => ['nullable', 'string', 'max:100'],
        ];
    }
}
