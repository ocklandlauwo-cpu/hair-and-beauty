<?php

namespace App\Support;

/**
 * Every line of a sale as one derived table: product lines (sale_items) and stationery service
 * lines (sale_services), each with its revenue and cost. Columns: sale_id, revenue, cost.
 * Other business types have no service lines, so their figures are the product lines alone.
 * Reads through RLS like the tables it unions.
 */
final class SaleLines
{
    public const SQL = '(SELECT sale_id, unit_price * quantity AS revenue, unit_cost * quantity AS cost FROM sale_items
        UNION ALL SELECT sale_id, unit_price * quantity AS revenue, material_cost AS cost FROM sale_services)';
}
