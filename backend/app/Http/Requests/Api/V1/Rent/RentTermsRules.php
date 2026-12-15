<?php

namespace App\Http\Requests\Api\V1\Rent;

/** Validation rules for rent terms (frequency, amount, due weekday, grace), optionally under a prefix such as `rent.`. */
class RentTermsRules
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(string $prefix = ''): array
    {
        $p = $prefix;

        return [
            "{$p}frequency" => ['required', 'string', 'in:daily,weekly'],
            "{$p}amount" => ['required', 'numeric', 'gt:0', 'max:9999999999999999', 'decimal:0,2'],
            "{$p}due_weekday" => ["required_if:{$p}frequency,weekly", "prohibited_if:{$p}frequency,daily", 'nullable', 'integer', 'between:1,7'],
            "{$p}grace_days" => ['nullable', 'integer', 'between:0,30'],
        ];
    }
}
