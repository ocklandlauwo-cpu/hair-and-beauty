<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Controller;
use App\Models\RentReconciliation;
use App\Services\Fleet\VehicleStatusService;
use App\Services\Rent\RentReconciliations;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Rent collection reconciliation (Vehicle V4): the period report, closing and reopening. */
class RentReconciliationController extends Controller
{
    public static function row(RentReconciliation $r): array
    {
        $user = fn ($u) => $u ? ['id' => $u->id, 'name' => $u->name] : null;
        $counted = (array) ($r->counted ?? []);
        $countedTotal = array_sum(array_map(fn ($v) => (float) $v, array_filter($counted, fn ($v) => $v !== null)));

        return [
            'id' => $r->id,
            'from' => $r->from_date->toDateString(),
            'to' => $r->to_date->toDateString(),
            'expected' => (float) $r->expected,
            'collected' => (float) $r->collected,
            'by_method' => $r->by_method ?? [],
            'counted' => (object) $counted,
            'counted_total' => $countedTotal,
            'pending_amount' => (float) $r->pending_amount,
            'notes' => $r->notes,
            'closed_by' => $user($r->closedBy),
            'closed_at' => $r->closed_at?->toIso8601String(),
            'reopened_by' => $user($r->reopenedBy),
            'reopened_at' => $r->reopened_at?->toIso8601String(),
            'reopen_reason' => $r->reopen_reason,
        ];
    }

    /** @return array{from: string, to: string} */
    private function range(Request $request, string $prefix = ''): array
    {
        $today = Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
        $v = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$today, function ($attr, $value, $fail) use ($request) {
                $from = $request->input('from');
                if (is_string($from) && strtotime($value) > strtotime($from.' +'.RentReconciliations::MAX_DAYS.' days')) {
                    $fail('A period can be at most '.RentReconciliations::MAX_DAYS.' days long.');
                }
            }],
        ], ['to.before_or_equal' => 'The period cannot end after today.']);

        return ['from' => $v['from'], 'to' => $v['to']];
    }

    public function report(Request $request): JsonResponse
    {
        ['from' => $from, 'to' => $to] = $this->range($request);
        $overlaps = RentReconciliations::closedOverlapping($from, $to)->with(['closedBy:id,name'])->get();
        $exact = $overlaps->first(fn (RentReconciliation $r) => $r->from_date->toDateString() === $from && $r->to_date->toDateString() === $to);

        return response()->json(['data' => RentReconciliations::figures($from, $to) + [
            'closed' => $exact ? self::row($exact) : null,
            'overlaps' => $overlaps->map(fn (RentReconciliation $r) => self::row($r))->all(),
        ]]);
    }

    public function index(): JsonResponse
    {
        $rows = RentReconciliation::with(['closedBy:id,name', 'reopenedBy:id,name'])
            ->orderByDesc('from_date')->orderByDesc('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (RentReconciliation $r) => self::row($r))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        ['from' => $from, 'to' => $to] = $this->range($request);
        $v = $request->validate([
            'counted' => ['present', 'array'],
            'counted.*' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $r = RentReconciliations::close($from, $to, $v['counted'], $v['notes'] ?? null, $request->user());

        return response()->json(['data' => self::row($r->load(['closedBy:id,name', 'reopenedBy:id,name']))], 201);
    }

    public function reopen(Request $request, int $reconciliation): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $r = RentReconciliations::reopen($reconciliation, $request->user(), $v['reason']);

        return response()->json(['data' => self::row($r->load(['closedBy:id,name', 'reopenedBy:id,name']))]);
    }
}
