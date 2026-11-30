<?php

use App\Support\Platform\SubscriptionMigrationChecks as Checks;
use App\Support\Subscription\SubscriptionPeriod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Businesses created by hand before subscriptions existed have no trial date and no entries,
 * so they would be read-only on deploy. Gives each of them (other than Hair & Beauty, which
 * has its migrated entry) a 30-day trial from deploy day: trial_ends_at = today + 29 in
 * Africa/Dar_es_Salaam, computed in PHP rather than with the database's CURRENT_DATE.
 *
 * Only touches businesses with a NULL trial_ends_at and no non-voided subscription entry,
 * so it is safe to re-run.
 *
 * down() is a no-op: once applied, a trial set here cannot be told apart from one the
 * Super Admin set later, so nothing is reverted.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $trialEnd = SubscriptionPeriod::today()->addDays(29)->toDateString();

        $db->transaction(function () use ($db, $trialEnd) {
            $db->table('businesses')
                ->where('id', '<>', Checks::HAIR_BEAUTY_ID)
                ->whereNull('trial_ends_at')
                ->whereNotExists(function ($q) {
                    $q->from('subscription_entries')
                        ->whereColumn('subscription_entries.business_id', 'businesses.id')
                        ->whereNull('subscription_entries.voided_at');
                })
                ->update(['trial_ends_at' => $trialEnd, 'updated_at' => now()]);
        });
    }

    public function down(): void
    {
        // No-op: we cannot know which trials this migration set (see class comment).
    }
};
