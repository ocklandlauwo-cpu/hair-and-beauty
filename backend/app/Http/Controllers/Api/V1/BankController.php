<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreBankDepositRequest;
use App\Http\Requests\Api\V1\StoreBankManualDepositRequest;
use App\Http\Requests\Api\V1\StoreBankWithdrawalRequest;
use App\Models\BankDeposit;
use App\Models\BankManualDeposit;
use App\Models\BankWithdrawal;
use App\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BankController extends Controller
{
    /**
     * Money received, by day, shop and payment method: sales that are not reverted and not made by a
     * customer order, plus customer-order payments (deposits, balances, refunds as negatives) that
     * are not voided, on the day they were paid. Columns: sale_date, location_id, payment_method, total_amount.
     */
    private const MONEY_IN = '(SELECT sale_date, location_id, payment_method, total_amount FROM sales
            WHERE is_reverted = false AND customer_order_id IS NULL
        UNION ALL SELECT paid_on, location_id, payment_method, amount FROM order_payments WHERE voided_at IS NULL)';

    /** by_type keys, always present: the three method types, plus 'other' for a code with no method row. */
    private const REPORT_TYPES = ['mobile_money', 'bank', 'cash', 'other'];

    /**
     * Daily sales per shop, split by payment method (grouped by the stored code, labelled with the
     * method's current name) and by method type, with the per-channel deposit status.
     *
     * Columns (meta.payment_methods) are the business's active methods plus any switched-off or
     * unknown code that still has sales in the range, so past sales always show and total.
     */
    public function salesReport(Request $request): JsonResponse
    {
        $this->authorize('viewSalesReport', BankDeposit::class);
        $validated = $request->validate([
            'from'        => ['required', 'date'],
            'to'          => ['required', 'date', 'after_or_equal:from'],
            'location_id' => ['nullable', 'integer'],
        ]);

        $locationId = $validated['location_id'] ?? null;
        $range = [$validated['from'], $validated['to'], $locationId, $locationId];

        // Product sales and Saloon Center sales per shop-day; a day with only saloon sales still gets a row
        $rows = DB::select("
            WITH product_sales AS (
                SELECT s.sale_date::date AS sale_date, s.location_id, COUNT(*) AS sales_count, SUM(s.total_amount) AS amount
                FROM ".self::MONEY_IN." s
                WHERE s.sale_date::date BETWEEN ? AND ?
                  AND (?::bigint IS NULL OR s.location_id = ?::bigint)
                GROUP BY s.sale_date::date, s.location_id
            ),
            saloon AS (
                SELECT ss.sale_date, ss.location_id, COUNT(*) AS saloon_count, SUM(ss.amount) AS saloon
                FROM saloon_sales ss
                WHERE ss.sale_date BETWEEN ? AND ?
                  AND (?::bigint IS NULL OR ss.location_id = ?::bigint)
                GROUP BY ss.sale_date, ss.location_id
            )
            SELECT
                COALESCE(p.sale_date, sl.sale_date) AS sale_date,
                l.id AS location_id,
                l.name AS location_name,
                COALESCE(p.sales_count, 0) AS sales_count,
                COALESCE(sl.saloon_count, 0) AS saloon_count,
                COALESCE(sl.saloon, 0) AS saloon,
                COALESCE(p.amount, 0) + COALESCE(sl.saloon, 0) AS total
            FROM product_sales p
            FULL OUTER JOIN saloon sl ON sl.sale_date = p.sale_date AND sl.location_id = p.location_id
            JOIN locations l ON l.id = COALESCE(p.location_id, sl.location_id)
            ORDER BY 1 DESC, l.name
        ", [...$range, ...$range]);

        // The split by stored payment method code
        $split = DB::select('
            SELECT s.sale_date::date AS sale_date, s.location_id, s.payment_method, SUM(s.total_amount) AS amount
            FROM '.self::MONEY_IN.' s
            WHERE s.sale_date::date BETWEEN ? AND ?
              AND (?::bigint IS NULL OR s.location_id = ?::bigint)
            GROUP BY 1, 2, 3
        ', $range);
        $amounts = [];
        foreach ($split as $s) {
            $amounts["{$s->location_id}|{$s->sale_date}"][$s->payment_method] = (float) $s->amount;
        }

        $methods = PaymentMethod::byCode();
        $columns = $this->reportColumns($methods, array_values(array_unique(array_column($split, 'payment_method'))));

        $deposits = BankDeposit::with('verifier:id,name')
            ->whereBetween('deposit_date', [$validated['from'], $validated['to']])
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->get();
        $channels = $this->depositChannels($columns, $methods, $deposits->pluck('channel')->unique()->values()->all());
        $deposits = $deposits->keyBy(fn ($d) => "{$d->location_id}|{$d->deposit_date->format('Y-m-d')}|{$d->channel}");

        $fmt = fn ($v) => number_format((float) $v, 2, '.', '');
        $typeOf = fn (string $code) => $methods->get($code)?->type ?? 'other';
        $zeroTypes = array_fill_keys(self::REPORT_TYPES, 0.0);

        $depositFor = function ($r, string $channel) use ($deposits, $fmt) {
            $d = $deposits->get("{$r->location_id}|{$r->sale_date}|{$channel}");

            return $d ? [
                'id'               => $d->id,
                'amount'           => $fmt($d->amount),
                'slip_reference'   => $d->slip_reference,
                'verified_at'      => $d->verified_at,
                'verified_by_name' => $d->verifier?->name,
            ] : null;
        };

        $totals = [
            'methods' => array_fill_keys(array_column($columns, 'code'), 0.0), 'by_type' => $zeroTypes,
            'sales_count' => 0, 'saloon_count' => 0, 'saloon' => 0.0, 'total' => 0.0,
        ];

        $data = collect($rows)->map(function ($r) use ($amounts, $columns, $channels, $typeOf, $zeroTypes, $fmt, $depositFor, &$totals) {
            $byCode = $amounts["{$r->location_id}|{$r->sale_date}"] ?? [];
            $byType = $zeroTypes;
            $rowMethods = [];
            foreach ($columns as $c) {
                $amount = $byCode[$c['code']] ?? 0.0;
                $rowMethods[$c['code']] = $fmt($amount);
                $byType[$typeOf($c['code'])] += $amount;
                $totals['methods'][$c['code']] += $amount;
            }
            foreach ($byType as $type => $amount) {
                $totals['by_type'][$type] += $amount;
            }
            $totals['sales_count'] += (int) $r->sales_count;
            $totals['saloon_count'] += (int) $r->saloon_count;
            $totals['saloon'] += (float) $r->saloon;
            $totals['total'] += (float) $r->total;

            return [
                'sale_date'     => $r->sale_date,
                'location_id'   => (int) $r->location_id,
                'location_name' => $r->location_name,
                'sales_count'   => (int) $r->sales_count,
                'saloon_count'  => (int) $r->saloon_count,
                // Pre-Project 4 keys, kept until the UI moves to methods/by_type: code cash, code nmb, mobile money type.
                'cash'          => $fmt($byCode['cash'] ?? 0),
                'nmb'           => $fmt($byCode['nmb'] ?? 0),
                'mobile'        => $fmt($byType['mobile_money']),
                'methods'       => $rowMethods,
                'by_type'       => array_map($fmt, $byType),
                'saloon'        => $fmt($r->saloon),
                'total'         => $fmt($r->total),
                'deposits'      => collect($channels)->mapWithKeys(fn ($ch) => [$ch['channel'] => $depositFor($r, $ch['channel'])])->all(),
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => [
                'payment_methods'  => $columns,
                'deposit_channels' => $channels,
                'totals'           => [
                    'sales_count'  => $totals['sales_count'],
                    'saloon_count' => $totals['saloon_count'],
                    'methods'      => array_map($fmt, $totals['methods']),
                    'by_type'      => array_map($fmt, $totals['by_type']),
                    'saloon'       => $fmt($totals['saloon']),
                    'total'        => $fmt($totals['total']),
                ],
            ],
        ]);
    }

    /**
     * The report's method columns: every active method, then any switched-off method or unknown
     * code with sales in the range (all methods in their sort order, unknown codes last).
     *
     * @param  Collection<string, PaymentMethod>  $methods
     * @param  list<string>  $soldCodes
     * @return list<array{code: string, name: string, type: ?string, is_active: bool, sort_order: ?int}>
     */
    private function reportColumns(Collection $methods, array $soldCodes): array
    {
        $columns = $methods->filter(fn (PaymentMethod $m) => $m->is_active || in_array($m->code, $soldCodes, true))
            ->map(fn (PaymentMethod $m) => [
                'code' => $m->code, 'name' => $m->name, 'type' => $m->type,
                'is_active' => $m->is_active, 'sort_order' => $m->sort_order,
            ])->values()->all();

        $unknown = array_values(array_diff($soldCodes, $methods->keys()->all()));
        sort($unknown);
        foreach ($unknown as $code) {
            $columns[] = ['code' => $code, 'name' => $code, 'type' => null, 'is_active' => false, 'sort_order' => null];
        }

        return $columns;
    }

    /**
     * The deposit channels of the report: one per bank or cash method column, then 'mobile' (all
     * mobile money methods together), 'saloon', and any other channel a deposit in the range uses
     * (e.g. a method that has no sales left in the range).
     *
     * @param  Collection<string, PaymentMethod>  $methods
     * @param  list<string>  $usedChannels
     * @return list<array{channel: string, name: string}>
     */
    private function depositChannels(array $columns, Collection $methods, array $usedChannels): array
    {
        $perMethod = array_filter($columns, fn ($c) => in_array($c['type'], BankDeposit::PER_METHOD_TYPES, true));
        $channels = array_values(array_map(fn ($c) => ['channel' => $c['code'], 'name' => $c['name']], $perMethod));
        // The pre-Project 4 UI reads deposits.nmb and deposits.cash: always present (null when unused).
        foreach (BankDeposit::LEGACY_REPORT_CHANNELS as $legacy) {
            if (! in_array($legacy, array_column($channels, 'channel'), true)) {
                $channels[] = ['channel' => $legacy, 'name' => $methods->get($legacy)?->name ?? $legacy];
            }
        }
        $channels[] = ['channel' => BankDeposit::MOBILE_CHANNEL, 'name' => BankDeposit::MOBILE_LABEL];
        $channels[] = ['channel' => BankDeposit::SALOON_CHANNEL, 'name' => 'Saloon'];

        $extra = array_values(array_diff($usedChannels, array_column($channels, 'channel')));
        sort($extra);
        foreach ($extra as $channel) {
            $channels[] = ['channel' => $channel, 'name' => $methods->get($channel)?->name ?? $channel];
        }

        return $channels;
    }

    /**
     * Verify that a shop's sales for one channel on a day reached the bank; the amount is
     * snapshotted now. A bank/cash channel takes that method's sales, 'mobile' the sales of every
     * mobile_money method of the business (on or off), 'saloon' the Saloon Center sales.
     */
    public function storeDeposit(StoreBankDepositRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $channel = $validated['channel'];

        $sameDay = fn () => BankDeposit::where('location_id', $validated['location_id'])
            ->whereDate('deposit_date', $validated['deposit_date']);

        if ($sameDay()->where('channel', $channel)->exists()) {
            return response()->json(['message' => 'This deposit has already been verified.'], 422);
        }

        $codes = $channel === BankDeposit::MOBILE_CHANNEL
            ? PaymentMethod::where('type', 'mobile_money')->pluck('code')->all()
            : [$channel];

        $amount = $channel === BankDeposit::SALOON_CHANNEL
            ? (float) DB::table('saloon_sales')
                ->where('location_id', $validated['location_id'])
                ->whereDate('sale_date', $validated['deposit_date'])
                ->sum('amount')
            : (float) DB::table(DB::raw(self::MONEY_IN.' AS s'))
                ->where('location_id', $validated['location_id'])
                ->whereDate('sale_date', $validated['deposit_date'])
                ->whereIn('payment_method', $codes)
                ->sum('total_amount');
        if ($amount <= 0) {
            return response()->json(['message' => 'There are no sales to verify for this payment method on this day.'], 422);
        }

        $deposit = BankDeposit::create([
            'location_id'    => $validated['location_id'],
            'deposit_date'   => $validated['deposit_date'],
            'channel'        => $validated['channel'],
            'amount'         => $amount,
            'slip_reference' => $validated['slip_reference'] ?? null,
            'verified_by'    => $request->user()->id,
            'verified_at'    => now(),
        ]);

        return response()->json(['data' => [
            'id'             => $deposit->id,
            'channel'        => $deposit->channel,
            'amount'         => number_format($amount, 2, '.', ''),
            'slip_reference' => $deposit->slip_reference,
        ]], 201);
    }

    /** Unverify a deposit (undo a mistaken verification). */
    public function destroyDeposit(BankDeposit $bankDeposit): JsonResponse
    {
        $this->authorize('delete', $bankDeposit);
        $bankDeposit->delete();

        return response()->json(null, 204);
    }

    public function storeWithdrawal(StoreBankWithdrawalRequest $request): JsonResponse
    {
        $withdrawal = BankWithdrawal::create([
            ...$request->validated(),
            'recorded_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $this->presentWithdrawal($withdrawal)], 201);
    }

    /** Money put into the bank by hand (not from sales), with the same fields as a withdrawal. */
    public function storeManualDeposit(StoreBankManualDepositRequest $request): JsonResponse
    {
        $deposit = BankManualDeposit::create([
            ...$request->validated(),
            'recorded_by' => $request->user()->id,
        ]);

        return response()->json(['data' => [
            'id'           => $deposit->id,
            'amount'       => $deposit->amount,
            'deposit_date' => $deposit->deposit_date->format('Y-m-d'),
            'reason'       => $deposit->reason,
        ]], 201);
    }

    /** Money In (verified sales deposits + manual deposits), Money Out (withdrawals) and the current amount. */
    public function summary(): JsonResponse
    {
        $this->authorize('viewAny', BankDeposit::class);

        $moneyIn  = (float) BankDeposit::sum('amount') + (float) BankManualDeposit::sum('amount');
        $moneyOut = (float) BankWithdrawal::sum('amount');
        $fmt = fn ($v) => number_format($v, 2, '.', '');

        return response()->json(['data' => [
            'money_in'           => $fmt($moneyIn),
            'money_out'          => $fmt($moneyOut),
            'current_amount'     => $fmt($moneyIn - $moneyOut),
            'recent_withdrawals' => BankWithdrawal::latest('withdrawal_date')->latest('id')->limit(3)->get()
                ->map(fn ($w) => $this->presentWithdrawal($w)),
        ]]);
    }

    /**
     * Every bank movement in a date range, newest first: verified sales deposits (money in, one per
     * shop-day-channel; source 'sales'), manual deposits (money in; source 'manual') and recorded
     * withdrawals (money out; source 'withdrawal'). meta carries the range totals for
     * the chosen direction and the page position.
     */
    public function transactions(Request $request): JsonResponse
    {
        $this->authorize('viewAny', BankDeposit::class);
        $validated = $request->validate([
            'from'      => ['required', 'date'],
            'to'        => ['required', 'date', 'after_or_equal:from'],
            'direction' => ['nullable', 'in:all,in,out'],
            'per_page'  => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $direction = $validated['direction'] ?? 'all';
        $range = [$validated['from'], $validated['to']];

        $deposits = BankDeposit::query()
            ->leftJoin('locations', 'locations.id', '=', 'bank_deposits.location_id')
            ->leftJoin('users', 'users.id', '=', 'bank_deposits.verified_by')
            ->whereBetween('bank_deposits.deposit_date', $range)
            ->selectRaw("'in' AS direction, 'sales' AS source, bank_deposits.id, bank_deposits.deposit_date AS date, bank_deposits.amount,
                bank_deposits.channel AS detail, bank_deposits.slip_reference, bank_deposits.location_id,
                locations.name AS location_name, users.name AS by_name");
        $manual = BankManualDeposit::query()
            ->leftJoin('users', 'users.id', '=', 'bank_manual_deposits.recorded_by')
            ->whereBetween('bank_manual_deposits.deposit_date', $range)
            ->selectRaw("'in' AS direction, 'manual' AS source, bank_manual_deposits.id, bank_manual_deposits.deposit_date AS date, bank_manual_deposits.amount,
                bank_manual_deposits.reason AS detail, NULL AS slip_reference, NULL::bigint AS location_id,
                NULL AS location_name, users.name AS by_name");
        $withdrawals = BankWithdrawal::query()
            ->leftJoin('users', 'users.id', '=', 'bank_withdrawals.recorded_by')
            ->whereBetween('bank_withdrawals.withdrawal_date', $range)
            ->selectRaw("'out' AS direction, 'withdrawal' AS source, bank_withdrawals.id, bank_withdrawals.withdrawal_date AS date, bank_withdrawals.amount,
                bank_withdrawals.reason AS detail, NULL AS slip_reference, NULL::bigint AS location_id,
                NULL AS location_name, users.name AS by_name");

        $query = match ($direction) {
            'in'    => $deposits->toBase()->unionAll($manual->toBase()),
            'out'   => $withdrawals->toBase(),
            default => $deposits->toBase()->unionAll($manual->toBase())->unionAll($withdrawals->toBase()),
        };
        $page = DB::query()->fromSub($query, 't')
            ->orderByDesc('date')->orderByDesc('direction')->orderByDesc('source')->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 50);

        $methods = PaymentMethod::byCode();
        $channelName = fn (string $c) => match ($c) {
            BankDeposit::MOBILE_CHANNEL => BankDeposit::MOBILE_LABEL,
            BankDeposit::SALOON_CHANNEL => 'Saloon',
            default                     => $methods->get($c)?->name ?? $c,
        };
        $fmt = fn ($v) => number_format((float) $v, 2, '.', '');
        $moneyIn = $direction === 'out' ? 0.0 : (float) BankDeposit::whereBetween('deposit_date', $range)->sum('amount')
            + (float) BankManualDeposit::whereBetween('deposit_date', $range)->sum('amount');
        $moneyOut = $direction === 'in' ? 0.0 : (float) BankWithdrawal::whereBetween('withdrawal_date', $range)->sum('amount');

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'direction'      => $r->direction,
                'source'         => $r->source,
                'id'             => (int) $r->id,
                'date'           => substr((string) $r->date, 0, 10),
                'amount'         => $fmt($r->amount),
                'description'    => $r->source === 'sales' ? $channelName($r->detail) : $r->detail,
                'channel'        => $r->source === 'sales' ? $r->detail : null,
                'slip_reference' => $r->slip_reference,
                'location_id'    => $r->location_id === null ? null : (int) $r->location_id,
                'location_name'  => $r->location_name,
                'by_name'        => $r->by_name,
            ])->values(),
            'meta' => [
                'money_in'     => $fmt($moneyIn),
                'money_out'    => $fmt($moneyOut),
                'net'          => $fmt($moneyIn - $moneyOut),
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'per_page'     => $page->perPage(),
                'total'        => $page->total(),
            ],
        ]);
    }

    private function presentWithdrawal(BankWithdrawal $w): array
    {
        return [
            'id'              => $w->id,
            'amount'          => $w->amount,
            'withdrawal_date' => $w->withdrawal_date->format('Y-m-d'),
            'reason'          => $w->reason,
        ];
    }
}
