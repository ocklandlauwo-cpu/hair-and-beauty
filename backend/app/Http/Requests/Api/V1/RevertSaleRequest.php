<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class RevertSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('sales.revert');
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5'],
        ];
    }
}
