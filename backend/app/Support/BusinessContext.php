<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

class BusinessContext
{
    private static ?int $id = null;

    public static function set(?int $businessId): void
    {
        self::$id = $businessId;
        DB::statement('SELECT set_config(?, ?, false)', ['app.business_id', $businessId === null ? '' : (string) $businessId]);
    }

    public static function id(): ?int
    {
        return self::$id;
    }

    public static function clear(): void
    {
        self::$id = null;
        DB::unprepared('RESET app.business_id');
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
            try {
                self::set($prevId);
                foreach (['role' => 'app.role', 'location_ids' => 'app.location_ids'] as $prop => $guc) {
                    if ($prev->$prop !== null && $prev->$prop !== '') {
                        DB::statement('SELECT set_config(?, ?, false)', [$guc, $prev->$prop]);
                    } else {
                        DB::unprepared("RESET {$guc}");
                    }
                }
            } catch (\Throwable) {
                // Connection may be closed or in error state
            }
        }
    }
}
