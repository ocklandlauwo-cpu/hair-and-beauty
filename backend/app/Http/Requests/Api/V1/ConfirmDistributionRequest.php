<?php

namespace App\Http\Requests\Api\V1;

use App\Rules\Quantity;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmDistributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        // Data scope: only a shop's seller (seller base role, tied to a shop) receives into it.
        return $user->hasPermission('distributions.confirm') && $user->role === 'seller';
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.distribution_item_id' => ['required', 'integer', 'exists:distribution_items,id'],
            'items.*.quantity_received' => ['required', 'bail', 'numeric', new Quantity(Quantity::forDistributionItems(), allowZero: true)],
        ];
    }
}
