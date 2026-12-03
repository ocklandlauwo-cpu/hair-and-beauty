<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BankDeposit;
use App\Models\PaymentMethod;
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
            // 'saloon', 'mobile' (all mobile money methods together), or the code of a bank or cash
            // method of the business, switched on or off (a switched-off method can still have past
            // sales to verify). Read through the model: business scope plus RLS. A mobile money
            // network's own code is never a channel: 'mobile' covers every network, on or off.
            'channel'        => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if ($value === BankDeposit::SALOON_CHANNEL || $value === BankDeposit::MOBILE_CHANNEL) {
                    return;
                }
                $ok = is_string($value) && PaymentMethod::where('code', $value)
                    ->whereIn('type', BankDeposit::PER_METHOD_TYPES)->exists();
                if (! $ok) {
                    $fail('The selected :attribute must be saloon, mobile, or a bank or cash payment method of this business.');
                }
            }],
            'slip_reference' => ['nullable', 'string', 'max:100'],
        ];
    }
}
