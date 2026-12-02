<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\IgnoresExpiryWithoutModule;
use Illuminate\Foundation\Http\FormRequest;

class StoreBatchRequest extends FormRequest
{
    use IgnoresExpiryWithoutModule;

    public function authorize(): bool
    {
        return $this->user()->hasPermission('batches.manage');
    }

    public function rules(): array
    {
        return [
            'batch_number' => ['nullable', 'string', 'max:50'],
            'expiry_date' => ['nullable', 'date', 'after:today'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
