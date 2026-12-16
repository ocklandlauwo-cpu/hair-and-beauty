<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\BusinessContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class SetDbSessionContext
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = Auth::guard('sanctum')->user();

        $userId = (string) ($user !== null ? $user->id : 0);
        $role = $user !== null ? ($user->role ?? 'guest') : 'guest';
        $locationIds = $user !== null && $user->location_id !== null
            ? json_encode([$user->location_id])
            : '[]';

        $businessId = $user?->business_id !== null ? (int) $user->business_id : null;
        $prevBusinessId = BusinessContext::id();

        // Capture previous values so we can restore them (supports nested/test contexts).
        $prev = DB::selectOne("
            SELECT
                current_setting('app.user_id', true)    AS user_id,
                current_setting('app.role', true)        AS role,
                current_setting('app.location_ids', true) AS location_ids
        ");

        try {
            BusinessContext::set($businessId);
            DB::statement('SELECT set_config(?, ?, false)', ['app.user_id', $userId]);
            DB::statement('SELECT set_config(?, ?, false)', ['app.role', $role]);
            DB::statement('SELECT set_config(?, ?, false)', ['app.location_ids', $locationIds]);

            return $next($request);
        } finally {
            // Each value is restored on its own, so one failure (e.g. a connection in an error state)
            // cannot leave the others from this request in place.
            try {
                BusinessContext::set($prevBusinessId);
            } catch (\Throwable) {
                // Connection may be closed or in error state
            }
            foreach (['user_id' => 'app.user_id', 'role' => 'app.role', 'location_ids' => 'app.location_ids'] as $prop => $guc) {
                try {
                    // Restore to whatever was set before this request (empty string → RESET).
                    if ($prev->$prop !== null && $prev->$prop !== '') {
                        DB::statement('SELECT set_config(?, ?, false)', [$guc, $prev->$prop]);
                    } else {
                        DB::unprepared("RESET {$guc}");
                    }
                } catch (\Throwable) {
                    // Connection may be closed or in error state
                }
            }
        }
    }
}
