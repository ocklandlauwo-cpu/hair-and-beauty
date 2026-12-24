<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\MachineReading;
use App\Support\BusinessContext;
use App\Support\CounterReconciliation;
use App\Support\Permissions;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Employee performance (stationery P3-3), owner only (reports.sales). One row per employee for a
 * period and shop. Nothing is scored or ranked; a counter gap is not proof of anything.
 *
 * - sales: counter sales they recorded (not reverted; a completed order's sale is under orders);
 * - services: service lines and units on those sales;
 * - orders: orders they completed (count, value); orders assigned to them done in the period, and
 *   assigned orders late now (confirmed or in progress past their deadline);
 * - wastage: approved entries they were responsible for, and the cost;
 * - counter gaps: unaccounted pages on the closed readings they recorded;
 * - attendance: days with a clock-in, and hours from the first clock-in to the last clock-out each day;
 *   only for attendance.view_all in a business with the attendance module and feature (else null).
 */
class EmployeePerformanceController extends Controller
{
    private const TZ = 'Africa/Dar_es_Salaam';

    public function __invoke(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('reports.sales')) {
            return Permissions::deniedResponse('reports.sales');
        }
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'location_id' => ['nullable', 'integer'],
        ]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $shop = $data['location_id'] ?? null;
        $inShop = fn (string $col) => fn ($q) => $q->when($shop, fn ($q) => $q->where($col, $shop));

        $sales = DB::table('sales')->where('is_reverted', false)->whereNull('customer_order_id')
            ->whereBetween('sale_date', [$from, $to])->tap($inShop('location_id'))
            ->groupBy('sold_by')->selectRaw('sold_by AS user_id, count(*) AS n, sum(total_amount) AS value')->get()->keyBy('user_id');
        $services = DB::table('sale_services as ss')->join('sales as s', 's.id', '=', 'ss.sale_id')
            ->where('s.is_reverted', false)->whereNull('s.customer_order_id')
            ->whereBetween('s.sale_date', [$from, $to])->tap($inShop('s.location_id'))
            ->groupBy('s.sold_by')->selectRaw('s.sold_by AS user_id, count(*) AS lines, sum(ss.quantity) AS units')->get()->keyBy('user_id');
        $completed = DB::table('customer_orders')->whereIn('status', ['completed', 'delivered'])
            ->whereBetween(DB::raw('completed_at::date'), [$from, $to])->tap($inShop('location_id'))
            ->groupBy('completed_by')->selectRaw('completed_by AS user_id, count(*) AS n, sum(total) AS value')->get()->keyBy('user_id');
        $assignedDone = DB::table('customer_orders')->whereNotNull('assigned_user_id')->whereIn('status', ['completed', 'delivered'])
            ->whereBetween(DB::raw('completed_at::date'), [$from, $to])->tap($inShop('location_id'))
            ->groupBy('assigned_user_id')->selectRaw('assigned_user_id AS user_id, count(*) AS n')->pluck('n', 'user_id');
        $assignedLate = DB::table('customer_orders')->whereNotNull('assigned_user_id')->whereIn('status', ['confirmed', 'in_progress'])
            ->whereNotNull('due_date')->where('due_date', '<', today()->toDateString())->tap($inShop('location_id'))
            ->groupBy('assigned_user_id')->selectRaw('assigned_user_id AS user_id, count(*) AS n')->pluck('n', 'user_id');
        $wastage = DB::table('wastage_entries')->whereNotNull('responsible_user_id')->where('status', 'approved')
            ->whereBetween('entry_date', [$from, $to])->tap($inShop('location_id'))
            ->groupBy('responsible_user_id')->selectRaw('responsible_user_id AS user_id, count(*) AS n, sum(total_cost) AS cost')->get()->keyBy('user_id');

        $gaps = [];
        $tolerance = CounterReconciliation::tolerance(Business::findOrFail(BusinessContext::id()));
        MachineReading::with('asset')->whereNotNull('closing')->whereBetween('reading_date', [$from, $to])
            ->when($shop, fn ($q) => $q->whereHas('asset', fn ($a) => $a->where('location_id', $shop)))
            ->get()->each(function (MachineReading $r) use (&$gaps, $tolerance) {
                $f = CounterReconciliation::figures($r, $r->asset, $tolerance);
                $gaps[$r->recorded_by]['readings'] = ($gaps[$r->recorded_by]['readings'] ?? 0) + 1;
                $gaps[$r->recorded_by]['pages'] = ($gaps[$r->recorded_by]['pages'] ?? 0) + max((int) $f['unaccounted'], 0);
            });

        // Attendance only for those who may see everyone's, in a business with attendance on.
        $user = $request->user();
        $entitlements = Entitlements::forUser($user);
        $withAttendance = $user->hasPermission('attendance.view_all')
            && ($entitlements === null || ($entitlements->hasModule('attendance') && $entitlements->hasFeature('attendance')));
        $attendance = $withAttendance ? $this->attendance($from, $to, $shop) : [];

        $ids = collect([$sales->keys(), $services->keys(), $completed->keys(), $assignedDone->keys(), $assignedLate->keys(),
            $wastage->keys(), array_keys($gaps), array_keys($attendance)])->flatten()->filter()->map(fn ($v) => (int) $v)->unique();
        // users has no row-level security: only this business's people.
        $people = DB::table('users')->where('business_id', BusinessContext::id())
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $ids->all()))
            ->whereIn('role', ['admin', 'store_keeper', 'seller'])
            ->orderBy('name')->get(['id', 'name', 'role', 'is_active']);

        $fmt = fn ($v) => number_format((float) $v, 2, '.', '');
        $rows = $people->map(fn ($u) => [
            'user_id' => $u->id,
            'name' => $u->name,
            'role' => $u->role,
            'is_active' => (bool) $u->is_active,
            'sales_count' => (int) ($sales[$u->id]->n ?? 0),
            'sales_value' => $fmt($sales[$u->id]->value ?? 0),
            'service_lines' => (int) ($services[$u->id]->lines ?? 0),
            'service_units' => (int) ($services[$u->id]->units ?? 0),
            'orders_completed' => (int) ($completed[$u->id]->n ?? 0),
            'orders_value' => $fmt($completed[$u->id]->value ?? 0),
            'assigned_done' => (int) ($assignedDone[$u->id] ?? 0),
            'assigned_late' => (int) ($assignedLate[$u->id] ?? 0),
            'wastage_entries' => (int) ($wastage[$u->id]->n ?? 0),
            'wastage_cost' => $fmt($wastage[$u->id]->cost ?? 0),
            'readings' => (int) ($gaps[$u->id]['readings'] ?? 0),
            'unaccounted_pages' => (int) ($gaps[$u->id]['pages'] ?? 0),
            'days_present' => $withAttendance ? (int) ($attendance[$u->id]['days'] ?? 0) : null,
            'hours' => $withAttendance ? number_format((float) ($attendance[$u->id]['hours'] ?? 0), 1, '.', '') : null,
        ])->values();

        $sum = fn (string $k) => $rows->sum(fn ($r) => (float) $r[$k]);

        return response()->json(['data' => [
            'period' => ['from' => $from, 'to' => $to],
            'attendance' => $withAttendance,
            'rows' => $rows,
            'totals' => [
                'sales_count' => (int) $sum('sales_count'), 'sales_value' => $fmt($sum('sales_value')),
                'service_lines' => (int) $sum('service_lines'), 'service_units' => (int) $sum('service_units'),
                'orders_completed' => (int) $sum('orders_completed'), 'orders_value' => $fmt($sum('orders_value')),
                'assigned_done' => (int) $sum('assigned_done'), 'assigned_late' => (int) $sum('assigned_late'),
                'wastage_entries' => (int) $sum('wastage_entries'), 'wastage_cost' => $fmt($sum('wastage_cost')),
                'readings' => (int) $sum('readings'), 'unaccounted_pages' => (int) $sum('unaccounted_pages'),
                'days_present' => $withAttendance ? (int) $sum('days_present') : null,
                'hours' => $withAttendance ? number_format($sum('hours'), 1, '.', '') : null,
            ],
        ]]);
    }

    /** @return array<int, array{days: int, hours: float}> per user: days with a clock-in, and hours worked */
    private function attendance(string $from, string $to, ?int $shop): array
    {
        $start = Carbon::parse($from, self::TZ)->startOfDay()->utc();
        $end = Carbon::parse($to, self::TZ)->endOfDay()->utc();
        $events = DB::table('attendance')->whereBetween('recorded_at', [$start, $end])
            ->when($shop, fn ($q) => $q->where('location_id', $shop))
            ->orderBy('recorded_at')->get(['user_id', 'action', 'recorded_at']);

        $days = [];
        foreach ($events as $e) {
            $at = Carbon::parse($e->recorded_at)->setTimezone(self::TZ);
            $d = &$days[$e->user_id][$at->toDateString()];
            if ($e->action === 'clock_in') {
                $d['in'] ??= $at;
            } else {
                $d['out'] = $at;
            }
            unset($d);
        }
        $out = [];
        foreach ($days as $userId => $byDay) {
            $present = array_filter($byDay, fn ($d) => isset($d['in']));
            $hours = 0.0;
            foreach ($present as $d) {
                if (isset($d['out']) && $d['out']->gt($d['in'])) {
                    $hours += $d['in']->diffInMinutes($d['out']) / 60;
                }
            }
            $out[$userId] = ['days' => count($present), 'hours' => $hours];
        }

        return $out;
    }
}
