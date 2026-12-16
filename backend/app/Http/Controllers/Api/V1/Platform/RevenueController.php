<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SubscriptionEntry;
use App\Support\Subscription\AccessStatus;
use App\Support\Subscription\SubscriptionPeriod;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Platform revenue: money actually received, i.e. non-voided entries with amount > 0, bucketed by
 * paid_at (a calendar date; "this month" etc. are relative to today in Africa/Dar_es_Salaam).
 * The from/to/business_id filters apply to the payment list only (100 per page, payments_meta);
 * totals, by_month and expiring are platform-wide.
 */
class RevenueController extends Controller
{
    public const EXPIRING_DAYS = 30;

    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'business_id' => ['nullable', 'integer', 'exists:businesses,id'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $payments = $this->payments($filters);
        $today = SubscriptionPeriod::today();

        return response()->json(['data' => [
            'totals' => $this->totals($today),
            'by_month' => $this->byMonth($today),
            'payments' => $payments['rows'],
            'payments_meta' => $payments['meta'],
            'expiring' => $this->expiring(),
        ]]);
    }

    private function received(): Builder
    {
        return SubscriptionEntry::query()->notVoided()->where('amount', '>', 0)->whereNotNull('paid_at');
    }

    private function sum(Carbon $from, Carbon $to): float
    {
        return (float) $this->received()->whereBetween('paid_at', [$from->toDateString(), $to->toDateString()])->sum('amount');
    }

    private function totals(Carbon $today): array
    {
        $month = $today->copy()->startOfMonth();
        $lastMonth = $month->copy()->subMonthNoOverflow();

        return [
            'this_month' => $this->sum($month, $month->copy()->endOfMonth()),
            'last_month' => $this->sum($lastMonth, $lastMonth->copy()->endOfMonth()),
            'this_year' => $this->sum($today->copy()->startOfYear(), $today->copy()->endOfYear()),
        ];
    }

    /** The last 12 months including the current one, oldest first, zero-filled. */
    private function byMonth(Carbon $today): array
    {
        $first = $today->copy()->startOfMonth()->subMonthsNoOverflow(11);
        $sums = $this->received()
            ->whereBetween('paid_at', [$first->toDateString(), $today->copy()->endOfMonth()->toDateString()])
            ->selectRaw("to_char(paid_at, 'YYYY-MM') AS month, SUM(amount) AS amount")
            ->groupByRaw("to_char(paid_at, 'YYYY-MM')")
            ->pluck('amount', 'month');

        return collect(range(0, 11))->map(function (int $i) use ($first, $sums) {
            $month = $first->copy()->addMonthsNoOverflow($i)->format('Y-m');

            return ['month' => $month, 'amount' => (float) ($sums[$month] ?? 0)];
        })->all();
    }

    public const PAYMENTS_PER_PAGE = 100;

    /** @return array{rows: list<array>, meta: array{current_page: int, last_page: int, per_page: int, total: int}} */
    private function payments(array $filters): array
    {
        $page = $this->received()
            ->with('business:id,name')
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('paid_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('paid_at', '<=', $to))
            ->when($filters['business_id'] ?? null, fn ($q, $id) => $q->where('business_id', $id))
            ->orderByDesc('paid_at')->orderByDesc('id')
            ->paginate(self::PAYMENTS_PER_PAGE, ['*'], 'page', (int) ($filters['page'] ?? 1));

        $rows = collect($page->items())
            ->map(fn (SubscriptionEntry $e) => [
                'id' => $e->id,
                'business' => ['id' => $e->business->id, 'name' => $e->business->name],
                'type' => $e->type,
                'amount' => (float) $e->amount,
                'payment_method' => $e->payment_method,
                'payment_reference' => $e->payment_reference,
                'paid_at' => $e->paid_at->toDateString(),
            ])->all();

        return ['rows' => $rows, 'meta' => [
            'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
        ]];
    }

    /** Active or trial businesses ending within the next 30 days, plus every business in grace; soonest first (same rule as the businesses list filter). */
    private function expiring(): array
    {
        return Business::query()
            ->with(['subscriptionEntries' => fn ($q) => $q->notVoided()])
            ->get(['id', 'name', 'is_active', 'trial_ends_at'])
            ->map(fn (Business $b) => [$b, AccessStatus::for($b)])
            ->filter(fn (array $pair) => $pair[1]->status === AccessStatus::GRACE
                || (in_array($pair[1]->status, [AccessStatus::ACTIVE, AccessStatus::TRIAL], true) && $pair[1]->daysLeft >= 0 && $pair[1]->daysLeft <= self::EXPIRING_DAYS))
            ->sortBy(fn (array $pair) => $pair[1]->endsAt->toDateString())
            ->map(fn (array $pair) => [
                'id' => $pair[0]->id,
                'name' => $pair[0]->name,
                'ends_at' => $pair[1]->endsAt->toDateString(),
                'days_left' => $pair[1]->daysLeft,
            ])->values()->all();
    }
}
