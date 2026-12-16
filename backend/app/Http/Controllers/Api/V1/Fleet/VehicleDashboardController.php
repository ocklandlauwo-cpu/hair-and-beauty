<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\RentPayment;
use App\Models\RentSuspension;
use App\Models\Vehicle;
use App\Models\VehicleIncident;
use App\Services\Fleet\FleetFinance;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The vehicle business dashboard (V6, SRS FR-17). Sections the user may not see come back null:
 * rent figures need rent.view, expenses fleet.view, surplus and per-vehicle performance both.
 */
class VehicleDashboardController extends Controller
{
    public const MAX_DAYS = 366;

    /** @return array{from: string, to: string} validated period, this month by default */
    public static function period(Request $request): array
    {
        $today = FleetFinance::today();
        $v = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
        ], ['to.before_or_equal' => 'The period cannot end after today.']);
        $from = $v['from'] ?? substr($today, 0, 8).'01';
        $to = $v['to'] ?? $today;
        if ($from > $to) {
            abort(response()->json(['message' => 'The start must not be after the end.', 'errors' => ['from' => ['The start must not be after the end.']]], 422));
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > self::MAX_DAYS) {
            abort(response()->json(['message' => 'A period can be at most 366 days long.', 'errors' => ['from' => ['A period can be at most 366 days long.']]], 422));
        }

        return ['from' => $from, 'to' => $to];
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $rent = $user->hasPermission('rent.view');
        $fleet = $user->hasPermission('fleet.view');
        if (! $rent && ! $fleet) {
            return Permissions::deniedResponse('fleet.view');
        }
        ['from' => $from, 'to' => $to] = self::period($request);

        $counts = Vehicle::selectRaw('status, count(*) AS n')->groupBy('status')->pluck('n', 'status');
        $byStatus = [];
        foreach (Vehicle::STATUSES as $s) {
            $byStatus[$s] = (int) ($counts[$s] ?? 0);
        }

        $collected = $rent ? FleetFinance::collected($from, $to) : null;
        $expenses = $fleet ? FleetFinance::expenses($from, $to) : null;
        $trend = FleetFinance::monthlyTrend();

        return response()->json(['data' => [
            'period' => ['from' => $from, 'to' => $to],
            'fleet' => [
                'by_status' => $byStatus,
                'vehicles' => array_sum($byStatus),
                'active_drivers' => Driver::where('status', 'active')->count(),
                'without_driver' => Vehicle::whereIn('status', Vehicle::COUNTED)->whereDoesntHave('openAssignment')->count(),
            ],
            'money' => $rent ? [
                'expected' => FleetFinance::expected($from, $to),
                'collected' => $collected,
                'arrears' => round(array_sum(FleetFinance::arrearsByVehicle()), 2),
                'pending_amount' => round((float) RentPayment::where('status', 'pending')->whereNull('voided_at')->sum('amount'), 2),
                'remaining_to_own' => FleetFinance::remainingToOwn(),
            ] : null,
            'spending' => $fleet ? ['expenses' => $expenses] : null,
            'surplus' => $rent && $fleet ? round($collected - $expenses, 2) : null,
            'trend' => array_map(fn ($m) => [
                'month' => $m['month'],
                'collected' => $rent ? $m['collected'] : null,
                'expenses' => $fleet ? $m['expenses'] : null,
            ], $trend),
            'vehicles' => $rent && $fleet ? FleetFinance::performance($from, $to) : null,
            'todo' => [
                'reminders_due' => $fleet ? count(FleetReminderController::due()) : null,
                'open_incidents' => $fleet ? VehicleIncident::where('status', 'open')->count() : null,
                'pending_payments' => $rent ? RentPayment::where('status', 'pending')->whereNull('voided_at')->count() : null,
                'pending_suspensions' => $rent ? RentSuspension::where('status', 'pending')->count() : null,
            ],
        ]]);
    }
}
