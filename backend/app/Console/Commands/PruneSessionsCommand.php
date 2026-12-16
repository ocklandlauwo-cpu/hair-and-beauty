<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\V1\Platform\ImpersonationController;
use App\Models\DriverPortalToken;
use App\Models\ImpersonationLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Hardening (scheduled hourly): closes "log in as" logs whose token expired without an Exit
 * (ended_at = started_at + the token lifetime) and deletes expired staff and driver-portal tokens.
 * All three are platform tables (no RLS), so no business context is needed.
 */
class PruneSessionsCommand extends Command
{
    protected $signature = 'auth:prune-sessions';

    protected $description = 'Close expired impersonation logs and delete expired staff and driver tokens';

    public function handle(): int
    {
        $ttl = ImpersonationController::TTL_MINUTES;
        $closed = ImpersonationLog::whereNull('ended_at')
            ->where('started_at', '<', now()->subMinutes($ttl))
            ->update([
                'ended_at' => DB::raw("started_at + interval '{$ttl} minutes'"),
                'updated_at' => now(),
            ]);

        $staff = PersonalAccessToken::whereNotNull('expires_at')->where('expires_at', '<', now())->delete();
        $drivers = DriverPortalToken::where('expires_at', '<', now())->delete();

        $this->info("Closed {$closed} impersonation log(s); deleted {$staff} staff and {$drivers} driver token(s).");

        return self::SUCCESS;
    }
}
