<?php

use App\Support\Platform\SubscriptionMigrationChecks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * plans: the platform's price sheet (a platform table, no RLS). Seeds starter, business and
 * professional. Features are cumulative; Project 3 enforces them.
 *
 * First of the 2026_11_27 subscription migrations, so it also runs their preflight: every
 * abort condition of the later ones (Hair & Beauty missing, other businesses without an owner
 * name, super admins with a location) is checked here before anything changes.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const BUSINESS_FEATURES = ['bank_cash', 'purchase_forecast', 'branch_transfers', 'attendance'];

    private const PROFESSIONAL_EXTRA = ['consolidated_dashboard', 'branch_comparison', 'excel_pdf_reports', 'priority_support'];

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            SubscriptionMigrationChecks::assertPreflight($db);

            $db->getSchemaBuilder()->create('plans', function (Blueprint $table) {
                $table->id();
                $table->string('code', 30)->unique();
                $table->string('name', 60);
                $table->decimal('monthly_price', 12, 2);
                $table->decimal('annual_price', 12, 2);
                $table->integer('max_shops');
                $table->integer('max_users');
                $table->integer('max_products')->nullable(); // NULL = unlimited
                $table->integer('sms_per_month')->default(0);
                $table->jsonb('features')->default('[]');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });

            $db->statement('ALTER TABLE plans ADD CONSTRAINT plans_prices_check CHECK (monthly_price >= 0 AND annual_price >= 0)');
            $db->statement("ALTER TABLE plans ADD CONSTRAINT plans_features_array_check CHECK (jsonb_typeof(features) = 'array')");

            $now = now();
            $plans = [
                ['starter', 'Starter', 25000, 287500, 1, 3, 2000, 0, []],
                ['business', 'Business', 40000, 460000, 3, 10, 10000, 40, self::BUSINESS_FEATURES],
                ['professional', 'Professional', 75000, 862500, 6, 30, 10000, 200, [...self::BUSINESS_FEATURES, ...self::PROFESSIONAL_EXTRA]],
            ];

            foreach ($plans as [$code, $name, $monthly, $annual, $shops, $users, $products, $sms, $features]) {
                $db->table('plans')->insert([
                    'code' => $code, 'name' => $name,
                    'monthly_price' => $monthly, 'annual_price' => $annual,
                    'max_shops' => $shops, 'max_users' => $users, 'max_products' => $products,
                    'sms_per_month' => $sms, 'features' => json_encode($features), 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement("GRANT SELECT, INSERT, UPDATE ON plans TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE plans_id_seq TO {$role}");
        });
    }

    public function down(): void
    {
        DB::connection($this->connection)->getSchemaBuilder()->dropIfExists('plans');
    }
};
