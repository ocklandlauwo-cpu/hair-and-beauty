<?php

namespace App\Services;

use App\Models\Business;
use App\Support\BusinessContext;
use App\Support\SaleLines;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ReportService
{
    public function weeklyPdf(string $from, string $to): Response
    {
        $data = $this->gatherData($from, $to, 'weekly');

        return $this->pdf('reports.weekly', $data)->download("weekly-report-{$from}-{$to}.pdf");
    }

    public function monthlyPdf(string $from, string $to): Response
    {
        $data = $this->gatherData($from, $to, 'monthly');

        return $this->pdf('reports.monthly', $data)->download("monthly-report-{$from}-{$to}.pdf");
    }

    /**
     * The rendered report PDF. If rendering fails while a logo is embedded, it is rendered again
     * without the logo (name only): a logo must never make a report fail.
     */
    public function pdf(string $view, array $data): DomPdf
    {
        try {
            $pdf = Pdf::loadView($view, $data)->setPaper('a4', 'portrait');
            $pdf->output(); // renders now; download()/output() reuse it

            return $pdf;
        } catch (\Throwable $e) {
            if (empty($data['brandLogo'])) {
                throw $e;
            }
            report($e);

            $pdf = Pdf::loadView($view, ['brandLogo' => null] + $data)->setPaper('a4', 'portrait');
            $pdf->output();

            return $pdf;
        }
    }

    public function gatherData(string $from, string $to, string $type): array
    {
        // Product and (stationery) service lines.
        $salesByLocation = DB::table(DB::raw(SaleLines::SQL.' as li'))
            ->join('sales as s', 's.id', '=', 'li.sale_id')
            ->join('locations as l', 'l.id', '=', 's.location_id')
            ->where('s.is_reverted', false)
            ->whereBetween('s.sale_date', [$from, $to])
            ->groupBy('l.id', 'l.name')
            ->select(
                'l.name as location_name',
                DB::raw('COUNT(DISTINCT s.id) as sale_count'),
                DB::raw('SUM(li.revenue) as revenue'),
                DB::raw('SUM(li.cost) as cogs'),
                DB::raw('SUM(li.revenue - li.cost) as gross_profit')
            )
            ->orderBy('l.name')
            ->get();

        $expenses = DB::table('expenses as e')
            ->join('locations as l', 'l.id', '=', 'e.location_id')
            ->where('e.business_line', 'shop')
            ->whereBetween('e.expense_date', [$from, $to])
            ->groupBy('l.id', 'l.name', 'e.category')
            ->select('l.name as location_name', 'e.category', DB::raw('SUM(e.amount) as total'))
            ->orderBy('l.name')
            ->orderBy('e.category')
            ->get();

        $expensesByCategory = DB::table('expenses')
            ->where('business_line', 'shop')
            ->whereBetween('expense_date', [$from, $to])
            ->groupBy('category')
            ->select('category', DB::raw('SUM(amount) as total'))
            ->orderBy('category')
            ->get();

        $totalRevenue = $salesByLocation->sum('revenue');
        $totalCogs = $salesByLocation->sum('cogs');
        $totalGrossProfit = $totalRevenue - $totalCogs;
        $totalExpenses = $expenses->sum('total');
        // Stationery: approved wastage (materials lost) is its own cost. 0 for other business types.
        $totalWastage = (float) DB::table('wastage_entries')->where('status', 'approved')
            ->whereBetween('entry_date', [$from, $to])->sum('total_cost');
        $netProfit = $totalGrossProfit - $totalExpenses - $totalWastage;

        // The current business's display name and logo (data URI: dompdf does not fetch URLs).
        $business = BusinessContext::id() === null ? null : Business::find(BusinessContext::id());

        return [
            'brandName' => $business?->displayName() ?? 'Biashara Kidigit',
            'brandLogo' => BusinessLogo::pdfDataUri($business),
            'from' => $from,
            'to' => $to,
            'generatedAt' => now()->setTimezone('Africa/Dar_es_Salaam')->format('Y-m-d H:i T'),
            'salesByLocation' => $salesByLocation,
            'expenses' => $expenses,
            'expensesByCategory' => $expensesByCategory,
            'totals' => [
                'sale_count' => $salesByLocation->sum('sale_count'),
                'revenue' => $totalRevenue,
                'cogs' => $totalCogs,
                'gross_profit' => $totalGrossProfit,
                'expenses' => $totalExpenses,
                'wastage' => $totalWastage,
                'net_profit' => $netProfit,
            ],
        ];
    }
}
