<?php

namespace App\Http\Requests\Api\V1\Rent;

/** Validation rules for rent terms (frequency, amount, due weekday or day of month, grace), optionally under a prefix such as `rent.`. */
class RentTermsRules
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(string $prefix = ''): array
    {
        $p = $prefix;

        return [
            "{$p}frequency" => ['required', 'string', 'in:daily,weekly,monthly'],
            "{$p}amount" => ['required', 'numeric', 'gt:0', 'max:9999999999999999', 'decimal:0,2'],
            "{$p}due_weekday" => ["required_if:{$p}frequency,weekly", "prohibited_unless:{$p}frequency,weekly", 'nullable', 'integer', 'between:1,7'],
            // Monthly: the day of the month rent is due (1-31; the month's last day when past it).
            "{$p}due_day" => ["required_if:{$p}frequency,monthly", "prohibited_unless:{$p}frequency,monthly", 'nullable', 'integer', 'between:1,31'],
            "{$p}grace_days" => ['nullable', 'integer', 'between:0,30'],
        ];
    }

    /**
     * Rent-to-own fields (all ignored for plain rent): the contract total is required, the purchase
     * deposit must stay below it, the cash value is optional.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function contractRules(string $prefix = ''): array
    {
        $p = $prefix;

        return [
            "{$p}kind" => ['nullable', 'string', 'in:rent,rent_to_own'],
            "{$p}contract_total" => ["required_if:{$p}kind,rent_to_own", 'nullable', 'numeric', 'gt:0', 'max:9999999999999999', 'decimal:0,2'],
            "{$p}purchase_deposit" => ['nullable', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2', "lt:{$p}contract_total"],
            "{$p}cash_value" => ['nullable', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,2'],
        ];
    }

    /** The contract part of validated input, ready for RentalAgreements::create. */
    public static function contract(array $v): array
    {
        if (($v['kind'] ?? 'rent') !== 'rent_to_own') {
            return ['kind' => 'rent'];
        }

        return [
            'kind' => 'rent_to_own',
            'contract_total' => $v['contract_total'],
            'purchase_deposit' => $v['purchase_deposit'] ?? 0,
            'cash_value' => $v['cash_value'] ?? null,
        ];
    }
}
