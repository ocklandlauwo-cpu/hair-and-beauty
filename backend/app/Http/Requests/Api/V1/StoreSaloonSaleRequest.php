<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\Quantity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSaloonSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('saloon.record');
    }

    public function rules(): array
    {
        $isAdmin = $this->user()?->role === 'admin';

        return [
            'location_id'       => $isAdmin
                ? ['required', 'integer', Rule::exists('locations', 'id')->where('type', 'shop')]
                : ['nullable', 'integer'],
            'provider_id'       => ['required', 'integer', 'exists:providers,id'],
            'saloon_service_id' => ['required', 'integer', 'exists:saloon_services,id'],
            // Optional product used (only kept for services with uses_product); never affects stock
            'product_id'        => ['nullable', 'integer', 'exists:products,id'],
            'product_quantity'  => ['nullable', 'required_with:product_id', 'bail', 'numeric', new Quantity(Quantity::forItems())],
            'amount'            => ['required', 'numeric', 'min:0.01'],
            'sale_date'         => ['required', 'date'],
        ];
    }
}
