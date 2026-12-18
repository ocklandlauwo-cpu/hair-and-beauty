<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\ActivePaymentMethod;
use App\Rules\Quantity;
use App\Support\Subscription\Entitlements;
use Illuminate\Foundation\Http\FormRequest;

class StoreSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('sales.record');
    }

    public function rules(): array
    {
        return [
            // An active payment method of the business (Project 4): replaces the fixed list.
            'payment_method' => ['required', 'string', new ActivePaymentMethod],
            'sale_date' => ['required', 'date'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            // A sale has product lines, service lines (stationery), or both.
            'items' => ['required_without:services', 'array'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'bail', 'numeric', new Quantity(Quantity::forItems())],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            // Stationery: a line in packs (quantity of packs; unit_price, if sent, per pack).
            'items.*.unit' => ['nullable', 'string', 'in:base,pack'],
            'items.*.batch_id' => ['nullable', 'integer', 'exists:batches,id'],
            // Stationery services: a whole number of charged units (pages, documents...) at the
            // service's fixed price; duplex prints two sides per sheet of per-sheet paper.
            'services' => ['required_without:items', 'array', 'max:50'],
            'services.*.service_id' => ['required', 'integer', 'exists:services,id'],
            'services.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'services.*.duplex' => ['sometimes', 'boolean'],
        ];
    }

    /** A client on a sale needs the customers module (403 module_disabled). */
    protected function passedValidation(): void
    {
        if ($this->filled('client_id')) {
            Entitlements::forUser($this->user())?->assertModule('customers');
        }
    }
}
