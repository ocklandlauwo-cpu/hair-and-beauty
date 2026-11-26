<?php

use App\Support\Platform\SubscriptionMigrationChecks as Checks;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Puts Hair & Beauty (business 1) on the Professional plan, paid 12 months at platform launch,
 * and makes businesses.owner_name NOT NULL.
 *
 * Runs on production data. Stops before changing anything if business 1 or the professional
 * plan does not exist, or another business has no owner name (same checks as the 090000
 * preflight). Safe to re-run: the entry is only inserted if it is not there yet.
 *
 * down() removes only what this added: the migrated entry, the plan and owner of business 1,
 * and the NOT NULL.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const OWNER = 'SmartOne Company';

    private const NOTE = 'Migrated: paid 12 months at platform launch';

    private const PERIOD_START = '2026-11-26';

    private const PERIOD_END = '2027-11-25';

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $problems = [];
            if (Checks::hairBeautyMissing($db)) {
                $problems[] = 'Business '.Checks::HAIR_BEAUTY_ID.' (Hair & Beauty) does not exist.';
            }
            $withoutOwner = Checks::businessesWithoutOwner($db);
            if ($withoutOwner !== []) {
                $problems[] = 'Businesses without an owner name (owner_name becomes NOT NULL): '.implode(', ', $withoutOwner).'.';
            }
            $plan = $db->table('plans')->where('code', 'professional')->first(['id', 'annual_price']);
            if ($plan === null) {
                $problems[] = 'Plan professional does not exist.';
            }
            if ($problems !== []) {
                throw new RuntimeException('Hair & Beauty subscription migration stopped before any change. '.implode(' ', $problems));
            }

            $db->table('businesses')->where('id', Checks::HAIR_BEAUTY_ID)->update([
                'owner_name' => self::OWNER,
                'plan_id' => $plan->id,
                'trial_ends_at' => null,
            ]);

            if (! $this->migratedEntry($db)->exists()) {
                $now = now();
                $db->table('subscription_entries')->insert([
                    'business_id' => Checks::HAIR_BEAUTY_ID,
                    'type' => 'subscription',
                    'plan_id' => $plan->id,
                    'billing_cycle' => 'annual',
                    'period_start' => self::PERIOD_START,
                    'period_end' => self::PERIOD_END,
                    'amount' => $plan->annual_price,
                    'payment_method' => 'other',
                    'note' => self::NOTE,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $db->statement('ALTER TABLE businesses ALTER COLUMN owner_name SET NOT NULL');
        });
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $db->statement('ALTER TABLE businesses ALTER COLUMN owner_name DROP NOT NULL');
            $this->migratedEntry($db)->delete();
            $db->table('businesses')->where('id', Checks::HAIR_BEAUTY_ID)->update([
                'owner_name' => null,
                'plan_id' => null,
            ]);
        });
    }

    /** The entry this migration inserts (no super admin created it). */
    private function migratedEntry(Connection $db): Builder
    {
        return $db->table('subscription_entries')
            ->where('business_id', Checks::HAIR_BEAUTY_ID)
            ->where('type', 'subscription')
            ->where('period_start', self::PERIOD_START)
            ->where('period_end', self::PERIOD_END)
            ->where('note', self::NOTE)
            ->whereNull('created_by');
    }
};
