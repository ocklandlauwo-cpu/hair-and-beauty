<?php

namespace App\Rules;

use App\Models\PaymentMethod;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The value must be the code of an ACTIVE payment method of the current business (read through
 * the model: business scope plus RLS, so another business's code fails like an unknown one).
 *
 * $keep: on an update, the record's current code stays valid even if that method has since been
 * switched off; only a new value has to be active.
 */
class ActivePaymentMethod implements ValidationRule
{
    public function __construct(private ?string $keep = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->keep !== null && $value === $this->keep) {
            return;
        }

        if (! PaymentMethod::isActiveCode($value)) {
            $fail('The selected :attribute is not an active payment method of this business.');
        }
    }
}
