<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vehicle V1: businesses.business_type and plans.business_type ('retail' | 'vehicle'), plans.max_vehicles,
 * and the six seeded vehicle plans. Both tables are existing (businesses is the tenant root, plans is a
 * platform table), so no new RLS or grants are needed: table-level grants cover the new columns.
 *
 * Existing rows become 'retail'. business_type is set at creation and never changes.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const TYPES = ['retail', 'vehicle'];

    /** code => [name, max_vehicles, monthly, annual, sms_per_month, max_users] */
    private const VEHICLE_PLANS = [
        'veh_micro' => ['Micro', 2, 5000, 50000, 60, 1],
        'veh_starter' => ['Starter', 5, 10000, 100000, 150, 3],
        'veh_standard' => ['Standard', 10, 20000, 200000, 300, 5],
        'veh_professional' => ['Professional', 30, 45000, 450000, 900, 30],
        'veh_business' => ['Business', 50, 75000, 750000, 1500, 50],
        'veh_enterprise' => ['Enterprise', 100, 130000, 1300000, 3000, 100],
    ];

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->assertUpPreflight($db);

            $types = $this->quotedList(self::TYPES);

            $db->statement("ALTER TABLE businesses ADD COLUMN business_type varchar(20) NOT NULL DEFAULT 'retail'");
            $db->statement("ALTER TABLE businesses ADD CONSTRAINT businesses_business_type_check CHECK (business_type::text = ANY (ARRAY[{$types}]))");

            $db->statement("ALTER TABLE plans ADD COLUMN business_type varchar(20) NOT NULL DEFAULT 'retail'");
            $db->statement('ALTER TABLE plans ADD COLUMN max_vehicles integer NULL');
            $db->statement("ALTER TABLE plans ADD CONSTRAINT plans_business_type_check CHECK (business_type::text = ANY (ARRAY[{$types}]))");
            $db->statement("ALTER TABLE plans ADD CONSTRAINT plans_max_vehicles_check CHECK ((business_type = 'retail' AND max_vehicles IS NULL) OR (business_type = 'vehicle' AND max_vehicles IS NOT NULL AND max_vehicles >= 1))");

            $now = now();
            foreach (self::VEHICLE_PLANS as $code => [$name, $vehicles, $monthly, $annual, $sms, $users]) {
                if ($db->table('plans')->where('code', $code)->exists()) {
                    continue;
                }

                $db->table('plans')->insert([
                    'code' => $code, 'name' => $name, 'business_type' => 'vehicle', 'max_vehicles' => $vehicles,
                    'monthly_price' => $monthly, 'annual_price' => $annual,
                    'max_shops' => 0, 'max_users' => $users, 'max_products' => null,
                    'sms_per_month' => $sms, 'features' => '[]', 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $db->statement("SET LOCAL lock_timeout = '10s'");
            $this->assertDownPreflight($db);

            $db->table('plans')->whereIn('code', array_keys(self::VEHICLE_PLANS))->delete();

            $db->statement('ALTER TABLE plans DROP CONSTRAINT plans_max_vehicles_check');
            $db->statement('ALTER TABLE plans DROP CONSTRAINT plans_business_type_check');
            $db->statement('ALTER TABLE plans DROP COLUMN max_vehicles');
            $db->statement('ALTER TABLE plans DROP COLUMN business_type');
            $db->statement('ALTER TABLE businesses DROP CONSTRAINT businesses_business_type_check');
            $db->statement('ALTER TABLE businesses DROP COLUMN business_type');
        });
    }

    private function assertUpPreflight(Connection $db): void
    {
        $problems = [];

        foreach (['businesses', 'plans'] as $table) {
            if ($db->selectOne('SELECT to_regclass(?) AS r', ["public.{$table}"])->r === null) {
                $problems[] = "{$table} is missing.";
            } elseif ($db->selectOne("SELECT 1 AS x FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name IN ('business_type', 'max_vehicles')", [$table])) {
                $problems[] = "{$table} already has business_type or max_vehicles.";
            }
        }

        if ($problems !== []) {
            throw new RuntimeException('Business type migration (up) stopped before any change. '.implode(' ', $problems));
        }
    }

    private function assertDownPreflight(Connection $db): void
    {
        $problems = [];
        $codes = array_keys(self::VEHICLE_PLANS);

        if ($db->table('businesses')->where('business_type', 'vehicle')->exists()) {
            $problems[] = 'A vehicle business exists.';
        }

        if ($db->table('plans')->where('business_type', 'vehicle')->whereNotIn('code', $codes)->exists()) {
            $problems[] = 'A vehicle plan other than the seeded ones exists.';
        }

        if ($db->table('businesses')->whereIn('plan_id', $db->table('plans')->where('business_type', 'vehicle')->select('id'))->exists()) {
            $problems[] = 'A business is on a vehicle plan.';
        }

        if ($problems !== []) {
            throw new RuntimeException('Business type migration (down) refused. '.implode(' ', $problems));
        }
    }

    private function quotedList(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'::text", $values));
    }
};
