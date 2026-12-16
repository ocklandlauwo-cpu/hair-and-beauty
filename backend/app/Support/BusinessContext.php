<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

class BusinessContext
{
    private static ?int $id = null;

    public static function set(?int $businessId): void
    {
        DB::statement('SELECT set_config(?, ?, false)', ['app.business_id', $businessId === null ? '' : (string) $businessId]);
        // Only update the PHP value once the DB session variable has actually changed.
        self::$id = $businessId;
    }

    public static function id(): ?int
    {
        return self::$id;
    }

    public static function clear(): void
    {
        DB::unprepared('RESET app.business_id');
        self::$id = null;
    }

    /**
     * Run $fn inside the given business, restoring the previous business/role/location context afterwards.
     */
    public static function run(Business|int $business, callable $fn, string $role = 'admin'): mixed
    {
        $businessId = $business instanceof Business ? $business->id : $business;

        $prevId = self::$id;
        $prev = DB::selectOne("
            SELECT
                current_setting('app.role', true)         AS role,
                current_setting('app.location_ids', true) AS location_ids
        ");

        try {
            self::set($businessId);
            DB::statement('SELECT set_config(?, ?, false)', ['app.role', $role]);
            DB::statement('SELECT set_config(?, ?, false)', ['app.location_ids', '[]']);

            return $fn();
        } finally {
            // Each value is restored on its own: a failure on one must not skip the others.
            // Do not mask an exception from $fn, but never fail silently either.
            try {
                self::set($prevId);
            } catch (\Throwable $e) {
                report($e);
            }
            foreach (['role' => 'app.role', 'location_ids' => 'app.location_ids'] as $prop => $guc) {
                try {
                    if ($prev->$prop !== null && $prev->$prop !== '') {
                        DB::statement('SELECT set_config(?, ?, false)', [$guc, $prev->$prop]);
                    } else {
                        DB::unprepared("RESET {$guc}");
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
    }
}
