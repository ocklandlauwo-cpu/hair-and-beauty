<?php

namespace App\Http\Requests\Api\V1\Platform;

use App\Models\Business;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\UserIdentity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The one-shot new-business wizard (Super Admin only; the route middleware enforces it). */
class StoreBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** The admin email is canonical (trimmed, lowercase), like the User model stores it. */
    protected function prepareForValidation(): void
    {
        $admin = $this->input('admin');
        if (is_array($admin) && is_string($admin['email'] ?? null)) {
            $admin['email'] = User::canonicalEmail($admin['email']);
            $this->merge(['admin' => $admin]);
        }
        // Contact phone stored like every other phone (255XXXXXXXXX).
        if (is_string($this->input('contact_phone')) && trim($this->input('contact_phone')) !== '') {
            $this->merge(['contact_phone' => PhoneNumber::normalize($this->input('contact_phone'))]);
        }
        if ($this->input('business_type') !== 'vehicle' && ! $this->singleShop() && ! $this->filled('store_name')) {
            $this->merge(['store_name' => 'Main Store']);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'industry' => ['required', 'string', 'max:50'],
            'contact_phone' => ['required', 'string', 'max:20'],
            'owner_name' => ['required', 'string', 'max:150'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'tin' => ['nullable', 'string', 'max:30'],
            'business_type' => ['required', Rule::in(Business::TYPES)],
            // An active plan of the chosen business type (a vehicle business can't be on a retail plan, nor the reverse).
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')->where('is_active', true)
                ->where('business_type', is_string($this->input('business_type')) ? $this->input('business_type') : 'retail')],

            'start' => ['required', Rule::in(['trial', 'payment'])],
            'payment' => ['exclude_unless:start,payment', 'required', 'array'],
            'payment.billing_cycle' => ['exclude_unless:start,payment', 'required', Rule::in(SubscriptionEntry::BILLING_CYCLES)],
            'payment.period_start' => ['exclude_unless:start,payment', 'nullable', 'date_format:Y-m-d'],
            'payment.amount' => ['exclude_unless:start,payment', 'required', 'numeric', 'min:0', 'max:9999999999'],
            'payment.payment_method' => ['exclude_unless:start,payment', 'required', Rule::in(SubscriptionEntry::PAYMENT_METHODS)],
            'payment.payment_reference' => ['exclude_unless:start,payment', 'nullable', 'string', 'max:100'],
            'payment.paid_at' => ['exclude_unless:start,payment', 'required', 'date_format:Y-m-d'],

            'admin' => ['required', 'array'],
            'admin.name' => ['required', 'string', 'max:255'],
            'admin.email' => ['required', 'email', 'max:255',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_string($value) && UserIdentity::emailIsTaken($value)) {
                        $fail('The email has already been taken.');
                    }
                },
            ],
            'admin.phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9][0-9\s\-]{6,19}$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (is_string($value) && UserIdentity::phoneIsTaken($value)) {
                        $fail('The phone has already been taken.');
                    }
                },
            ],
            'admin.password' => ['required', 'string', 'min:8'],

            // A vehicle business has no store or shops: the fields are ignored. A single-shop stationery
            // business has exactly one shop and no store.
            'store_name' => $this->singleShop() ? ['exclude'] : ['exclude_if:business_type,vehicle', 'required', 'string', 'max:100'],
            'shops' => ['exclude_if:business_type,vehicle', 'required', 'array', 'min:1', ...($this->singleShop() ? ['max:1'] : [])],
            'single_shop' => ['exclude_unless:business_type,stationery', 'sometimes', 'boolean'],
            'shops.*' => ['exclude_if:business_type,vehicle', 'required', 'string', 'max:100', 'distinct'],
            // "Wholesale & Retail": a retail business created with the wholesale_tier module on.
            'wholesale' => ['exclude_if:business_type,vehicle', 'sometimes', 'boolean'],
        ];
    }

    /** A stationery business that buys straight into its one shop (no store, no distribution). */
    public function singleShop(): bool
    {
        return $this->input('business_type') === 'stationery' && filter_var($this->input('single_shop'), FILTER_VALIDATE_BOOLEAN);
    }
}
