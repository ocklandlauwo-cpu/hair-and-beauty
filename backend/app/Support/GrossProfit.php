<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gross profit as the dashboard shows it: sum((unit_price - unit_cost) x quantity) over the items
 * of non-reverted sales, plus their service lines (price x units - material cost). $scope narrows the sales (dates, shop); columns are `sales.*` only
 * (it is applied to the product and the service lines alike). Reads through RLS, so run it in the business's context.
 */
final class GrossProfit
{
    /** @param  (callable(Builder): mixed)|null  $scope */
    public static function sum(?callable $scope = null): float
    {
        $query = DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.is_reverted', false);

        if ($scope !== null) {
            $scope($query);
        }

        $products = (float) $query
            ->selectRaw('COALESCE(SUM((sale_items.unit_price - sale_items.unit_cost) * sale_items.quantity), 0) as total')
            ->value('total');

        // Stationery service lines: price × units − material cost. None for other business types.
        $services = DB::table('sale_services')
            ->join('sales', 'sales.id', '=', 'sale_services.sale_id')
            ->where('sales.is_reverted', false);
        if ($scope !== null) {
            $scope($services);
        }

        return $products + (float) $services
            ->selectRaw('COALESCE(SUM(sale_services.unit_price * sale_services.quantity - sale_services.material_cost), 0) as total')
            ->value('total');
    }
}
