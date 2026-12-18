<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Models\Business;
use App\Support\BusinessContext;
use Illuminate\Validation\Validator;

/**
 * Stationery product fields: an optional pack (name, size in base units, price), brand,
 * specification, size and usage. Refused for other business types. A pack price must divide into a
 * whole-cent price per base unit, so every sale line stays exact.
 */
trait ValidatesStationeryProduct
{
    public const STATIONERY_FIELDS = ['pack_name', 'pack_size', 'pack_price', 'brand', 'specification', 'size', 'usage'];

    /** @return array<string, list<mixed>> */
    protected function stationeryRules(): array
    {
        return [
            'pack_name' => ['nullable', 'string', 'max:30', 'required_with:pack_size,pack_price'],
            'pack_size' => ['nullable', 'integer', 'min:2', 'max:100000', 'required_with:pack_name'],
            'pack_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'required_with:pack_name'],
            'brand' => ['nullable', 'string', 'max:60'],
            'specification' => ['nullable', 'string', 'max:100'],
            'size' => ['nullable', 'string', 'max:30'],
            'usage' => ['sometimes', 'string', 'in:sale,service,both'],
        ];
    }

    protected function validateStationeryProduct(Validator $validator): void
    {
        // A pack is set, changed or removed as a whole, so its price is always checked against its size.
        $packSent = array_filter(['pack_name', 'pack_size', 'pack_price'], fn (string $f) => $this->has($f));
        if ($packSent !== [] && count($packSent) < 3) {
            $validator->errors()->add('pack_name', 'Send the pack name, size and price together.');

            return;
        }
        $sent = array_filter(self::STATIONERY_FIELDS, fn (string $f) => $this->filled($f));
        if ($sent === []) {
            return;
        }
        $type = Business::whereKey(BusinessContext::id() ?? $this->user()?->business_id)->value('business_type');
        if ($type !== 'stationery') {
            foreach ($sent as $field) {
                $validator->errors()->add($field, 'This field is for stationery businesses.');
            }

            return;
        }
        if ($validator->errors()->hasAny(['pack_size', 'pack_price']) || ! $this->filled('pack_size') || ! $this->filled('pack_price')) {
            return;
        }
        $size = (int) $this->input('pack_size');
        $cents = (int) round((float) $this->input('pack_price') * 100);
        if ($cents % $size !== 0) {
            $per = intdiv($cents, $size);
            $validator->errors()->add('pack_price', sprintf(
                'The pack price must give an exact price per %s: %s ÷ %d is not exact. Try %s or %s.',
                $this->input('unit') ?: 'unit', number_format($cents / 100, 2), $size,
                number_format($per * $size / 100, 2), number_format(($per + 1) * $size / 100, 2),
            ));
        }
    }
}
