<?php

namespace App\Http\Requests\Api\V1\Platform;

use App\Models\SubscriptionEntry;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** A payment, add-on or "add days" extension recorded by the Super Admin (route middleware enforces the role). */
class StoreSubscriptionEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $paid = fn () => is_numeric($this->input('amount')) && (float) $this->input('amount') > 0;

        return [
            'type' => ['required', Rule::in(SubscriptionEntry::TYPES)],

            // An active plan, or the business's current plan even if since deactivated (a renewal).
            'plan_id' => ['exclude_unless:type,subscription', 'required', 'integer',
                Rule::exists('plans', 'id')
                    ->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $this->route('business')?->plan_id ?? 0))
                    // Only a plan of the business's own type.
                    ->where('business_type', $this->route('business')?->business_type ?? 'retail')],
            'billing_cycle' => ['exclude_unless:type,subscription', 'required', Rule::in(SubscriptionEntry::BILLING_CYCLES)],

            // A vehicle business has no branches, so the branch add-on is refused for it.
            'addon_type' => ['exclude_unless:type,addon', 'required', Rule::in(
                ($this->route('business')?->business_type ?? 'retail') === 'vehicle'
                    ? array_values(array_diff(SubscriptionEntry::ADDON_TYPES, ['branch']))
                    : SubscriptionEntry::ADDON_TYPES
            )],
            'addon_quantity' => ['exclude_unless:type,addon', 'required', 'integer', 'min:1', 'max:100000'],

            'days' => ['exclude_unless:type,extension', 'required', 'integer', 'min:1', 'max:366'],

            'period_start' => ['exclude_if:type,extension', 'nullable', 'date_format:Y-m-d'],
            'period_end' => ['exclude_if:type,extension', 'nullable', 'date_format:Y-m-d', 'after_or_equal:period_start'],

            // An extension is always free: its payment fields are dropped and the amount forced to 0.
            'amount' => ['exclude_if:type,extension', 'required', 'numeric', 'min:0', 'max:9999999999'],
            'payment_method' => ['exclude_if:type,extension', Rule::requiredIf($paid), 'nullable', Rule::in(SubscriptionEntry::PAYMENT_METHODS)],
            'payment_reference' => ['exclude_if:type,extension', 'nullable', 'string', 'max:100'],
            'paid_at' => ['exclude_if:type,extension', Rule::requiredIf($paid), 'nullable', 'date_format:Y-m-d'],

            'note' => [Rule::requiredIf(fn () => $this->input('type') === 'extension'), 'nullable', 'string', 'max:1000'],
        ];
    }

    /** SRS decision 5: an SMS add-on is whole packs at the one pack price (config billing.sms_pack). */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($this->input('type') !== 'addon' || $this->input('addon_type') !== 'sms' || $validator->errors()->hasAny(['addon_quantity', 'amount'])) {
                return;
            }
            ['size' => $size, 'price' => $price] = config('billing.sms_pack');
            $qty = (int) $this->input('addon_quantity');
            if ($size < 1 || $qty % $size !== 0) {
                $validator->errors()->add('addon_quantity', "SMS are sold in packs of {$size}.");

                return;
            }
            $packs = intdiv($qty, $size);
            $expected = $packs * $price;
            if (round((float) $this->input('amount'), 2) !== round((float) $expected, 2)) {
                $validator->errors()->add('amount', sprintf('%d %s of %d SMS cost TZS %s.', $packs, $packs === 1 ? 'pack' : 'packs', $size, number_format($expected)));
            }
        }];
    }
}
