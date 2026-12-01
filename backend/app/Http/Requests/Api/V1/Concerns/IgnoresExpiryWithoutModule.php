<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Support\Subscription\Entitlements;

/**
 * Without the expiry_tracking module, batch expiry dates are ignored: they
 * are dropped before validation, so they are neither checked nor stored.
 * Handles a top-level expiry_date and items.*.expiry_date.
 */
trait IgnoresExpiryWithoutModule
{
    protected function prepareForValidation(): void
    {
        if (Entitlements::forUser($this->user())?->hasModule('expiry_tracking') ?? true) {
            return;
        }

        $this->getInputSource()->remove('expiry_date');

        $items = $this->input('items');
        if (is_array($items)) {
            foreach ($items as $i => $item) {
                if (is_array($item)) {
                    unset($items[$i]['expiry_date']);
                }
            }
            $this->merge(['items' => $items]);
        }
    }
}
