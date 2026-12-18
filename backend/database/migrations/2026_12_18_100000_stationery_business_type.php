<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stationery business type (spec 2026-12-18-stationery-business-design.md): businesses and plans may
 * be `stationery`, and three stationery plans are seeded as copies of the retail Starter, Business
 * and Professional plans (adjustable on the Plans page). Additive.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const RETAIL_CODES = ['starter', 'business', 'professional'];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    private function types(Connection $db, array $types): void
    {
        $list = implode(', ', array_map(fn ($t) => "'{$t}'::text", $types));
        $db->statement('ALTER TABLE businesses DROP CONSTRAINT businesses_business_type_check');
        $db->statement("ALTER TABLE businesses ADD CONSTRAINT businesses_business_type_check CHECK (business_type::text = ANY (ARRAY[{$list}]))");
        $db->statement('ALTER TABLE plans DROP CONSTRAINT plans_business_type_check');
        $db->statement("ALTER TABLE plans ADD CONSTRAINT plans_business_type_check CHECK (business_type::text = ANY (ARRAY[{$list}]))");
    }

    public function up(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->types($db, ['retail', 'vehicle', 'stationery']);
            // Only vehicle plans have a vehicle limit.
            $db->statement('ALTER TABLE plans DROP CONSTRAINT plans_max_vehicles_check');
            $db->statement("ALTER TABLE plans ADD CONSTRAINT plans_max_vehicles_check CHECK (
                (business_type IN ('retail', 'stationery') AND max_vehicles IS NULL)
                OR (business_type = 'vehicle' AND max_vehicles IS NOT NULL AND max_vehicles >= 1))");

            foreach (self::RETAIL_CODES as $code) {
                if ($db->table('plans')->where('code', "stat_{$code}")->exists()) {
                    continue;
                }
                $db->statement("
                    INSERT INTO plans (code, name, monthly_price, annual_price, max_shops, max_users, max_products, sms_per_month, features, is_active, created_at, updated_at, business_type, max_vehicles)
                    SELECT 'stat_' || code, name, monthly_price, annual_price, max_shops, max_users, max_products, sms_per_month, features, is_active, now(), now(), 'stationery', NULL
                    FROM plans WHERE code = ?", [$code]);
            }
        });
    }

    public function down(): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db) {
            $n = $db->table('businesses')->where('business_type', 'stationery')->count();
            if ($n > 0) {
                throw new RuntimeException("Stationery migration (down) stopped before any change. {$n} stationery businesses exist.");
            }
            $db->table('plans')->where('business_type', 'stationery')->delete();
            $db->statement('ALTER TABLE plans DROP CONSTRAINT plans_max_vehicles_check');
            $db->statement("ALTER TABLE plans ADD CONSTRAINT plans_max_vehicles_check CHECK (
                (business_type = 'retail' AND max_vehicles IS NULL)
                OR (business_type = 'vehicle' AND max_vehicles IS NOT NULL AND max_vehicles >= 1))");
            $this->types($db, ['retail', 'vehicle']);
        });
    }
};
