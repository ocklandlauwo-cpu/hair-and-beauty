<?php

namespace App\Services\Rent;

use App\Services\Fleet\VehicleStatusService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Business-time-zone dates on which a vehicle was in a paused status (maintenance, accident) for any
 * moment of the day, read from vehicle_status_changes (created_at is UTC).
 */
class PausedDays
{
    public const STATUSES = ['maintenance', 'accident'];

    /**
     * @param  list<int>  $vehicleIds
     * @return array<int, array<string, true>> vehicle id => [Y-m-d => true]
     */
    public static function forVehicles(array $vehicleIds, string $from, string $to): array
    {
        $result = array_fill_keys($vehicleIds, []);
        if ($vehicleIds === [] || $from > $to) {
            return $result;
        }

        $tz = VehicleStatusService::TIMEZONE;
        $fromUtc = CarbonImmutable::parse($from, $tz)->startOfDay()->utc();
        $toUtc = CarbonImmutable::parse($to, $tz)->addDay()->startOfDay()->utc(); // exclusive
        $ids = implode(',', array_map('intval', $vehicleIds));

        // The last change before $from (status carried in) plus every change inside the range, in one query.
        $rows = DB::select("
            SELECT vehicle_id, from_status, to_status, created_at FROM (
                (SELECT DISTINCT ON (vehicle_id) id, vehicle_id, from_status, to_status, created_at
                   FROM vehicle_status_changes
                  WHERE vehicle_id IN ({$ids}) AND created_at < ?
                  ORDER BY vehicle_id, created_at DESC, id DESC)
                UNION ALL
                (SELECT id, vehicle_id, from_status, to_status, created_at
                   FROM vehicle_status_changes
                  WHERE vehicle_id IN ({$ids}) AND created_at >= ? AND created_at < ?)
            ) changes
            ORDER BY vehicle_id, created_at, id
        ", [$fromUtc->format('Y-m-d H:i:s'), $fromUtc->format('Y-m-d H:i:s'), $toUtc->format('Y-m-d H:i:s')]);

        $byVehicle = [];
        foreach ($rows as $row) {
            $byVehicle[(int) $row->vehicle_id][] = $row;
        }

        foreach ($byVehicle as $vehicleId => $changes) {
            $first = $changes[0];
            $firstAt = CarbonImmutable::parse($first->created_at, 'UTC');
            // Status at $from: the last change before it; with none, what the first change in range left.
            $status = $firstAt->lt($fromUtc) ? $first->to_status : $first->from_status;
            $since = $fromUtc;

            foreach ($changes as $change) {
                $at = CarbonImmutable::parse($change->created_at, 'UTC');
                if ($at->lt($fromUtc)) {
                    continue;
                }
                if (in_array($status, self::STATUSES, true)) {
                    self::mark($result[$vehicleId], $since, $at, $tz);
                }
                $status = $change->to_status;
                $since = $at;
            }
            if (in_array($status, self::STATUSES, true)) {
                self::mark($result[$vehicleId], $since, $toUtc, $tz);
            }
        }

        return $result;
    }

    /** Mark every local date touched by [$start, $end); a zero-length interval still marks its date. */
    private static function mark(array &$days, CarbonImmutable $start, CarbonImmutable $end, string $tz): void
    {
        $first = $start->setTimezone($tz)->toDateString();
        $last = $end->gt($start) ? $end->subSecond()->setTimezone($tz)->toDateString() : $first;
        for ($d = CarbonImmutable::parse($first, $tz); $d->toDateString() <= $last; $d = $d->addDay()) {
            $days[$d->toDateString()] = true;
        }
    }
}
