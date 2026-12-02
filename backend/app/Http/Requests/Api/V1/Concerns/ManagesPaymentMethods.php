<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\PaymentMethod;
use App\Support\Permissions;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Shared by the payment method write requests: the settings.manage gate and the field rules. */
trait ManagesPaymentMethods
{
    public function authorize(): bool
    {
        if (! $this->user()->hasPermission('settings.manage')) {
            throw new HttpResponseException(Permissions::deniedResponse('settings.manage'));
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    /** Name: at most 60 characters, unique in the business ignoring case (the scope and RLS limit the read to it). */
    protected function nameRules(?int $ignoreId): array
    {
        return ['string', 'min:1', 'max:60', function (string $attribute, mixed $value, \Closure $fail) use ($ignoreId) {
            if (! is_string($value)) {
                return;
            }
            $taken = PaymentMethod::whereRaw('lower(name) = ?', [mb_strtolower($value)])
                ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
                ->exists();
            if ($taken) {
                $fail('A payment method with this name already exists.');
            }
        }];
    }

    protected function typeRules(): array
    {
        return ['string', 'in:'.implode(',', PaymentMethod::TYPES)];
    }

    protected function sortOrderRules(): array
    {
        return ['integer', 'min:0', 'max:100000'];
    }
}
