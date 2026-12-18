<?php

namespace App\Http\Requests\Api\V1\Concerns;

use App\Support\Permissions;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Product prices need products.set_prices on top of products.manage.
 *
 * Creating a product always sets its prices (they are required), so a holder of products.manage
 * without products.set_prices cannot create one. Updating is refused only when a price field is
 * sent. Refusals are 403 permission_denied naming products.set_prices.
 */
trait GuardsProductPrices
{
    /**
     * The fields that set what a product sells for, including the wholesale tier boundary. Every
     * pack field counts: the pack size (and dropping the pack) changes the price per unit too.
     */
    public const PRICE_FIELDS = ['wholesale_price', 'retail_price', 'wholesale_threshold', 'pack_name', 'pack_size', 'pack_price'];

    /** products.manage, then products.set_prices when $pricesSet. */
    protected function authorizeProductWrite(bool $pricesSet): bool
    {
        $user = $this->user();

        if (! $user->hasPermission('products.manage')) {
            return false;
        }

        if ($pricesSet && ! $user->hasPermission('products.set_prices')) {
            throw new HttpResponseException(Permissions::deniedResponse('products.set_prices'));
        }

        return true;
    }
}
