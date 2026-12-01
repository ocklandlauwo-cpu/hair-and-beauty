<?php

use App\Support\Platform\SubscriptionMigrationChecks as Checks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Project 3: per-business modules and settings, and two new plan features.
 *
 * Preflight (before any change): Hair & Beauty (business 1) and the professional plan exist.
 * Hair & Beauty gets all six modules; the professional plan gains ai_reports and asked_products
 * (appended only if missing) so nothing Hair & Beauty uses today becomes locked.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const MODULES = ['customers', 'saloon_center', 'attendance', 'distribution', 'expiry_tracking', 'wholesale_tier'];

    private const NEW_FEATURES = ['ai_reports', 'asked_products'];

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $problems = [];
        if (Checks::hairBeautyMissing($db)) {
            $problems[] = 'Business '.Checks::HAIR_BEAUTY_ID.' (Hair & Beauty) does not exist.';
        }
        if (! $db->table('plans')->where('code', 'professional')->exists()) {
            $problems[] = 'The professional plan does not exist.';
        }
        if ($problems !== []) {
            throw new RuntimeException('Modules migration stopped before any change. '.implode(' ', $problems));
        }

        $db->transaction(function () use ($db) {
            $db->statement("ALTER TABLE businesses ADD COLUMN modules jsonb NOT NULL DEFAULT '[]'::jsonb");
            $db->statement("ALTER TABLE businesses ADD COLUMN settings jsonb NOT NULL DEFAULT '{}'::jsonb");

            $db->table('businesses')->where('id', Checks::HAIR_BEAUTY_ID)
                ->update(['modules' => json_encode(self::MODULES)]);

            $plan = $db->table('plans')->where('code', 'professional')->lockForUpdate()->first();
            $features = json_decode($plan->features, true) ?: [];
            $merged = array_values(array_unique([...$features, ...self::NEW_FEATURES]));
            $db->table('plans')->where('id', $plan->id)->update(['features' => json_encode($merged)]);
        });
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $plan = $db->table('plans')->where('code', 'professional')->lockForUpdate()->first();
            if ($plan) {
                $features = array_values(array_diff(json_decode($plan->features, true) ?: [], self::NEW_FEATURES));
                $db->table('plans')->where('id', $plan->id)->update(['features' => json_encode($features)]);
            }
            $db->statement('ALTER TABLE businesses DROP COLUMN IF EXISTS settings');
            $db->statement('ALTER TABLE businesses DROP COLUMN IF EXISTS modules');
        });
    }
};
