<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * subscription_entries: every payment, add-on and extension a business gets (a platform
 * table, no RLS; only Super Admin endpoints write it). Entries are never edited or deleted:
 * a mistake is voided (voided_at, voided_by, void_reason) and re-entered.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const TYPES = ['subscription', 'addon', 'extension'];

    private const BILLING_CYCLES = ['monthly', 'annual'];

    private const ADDON_TYPES = ['branch', 'user', 'sms'];

    private const PAYMENT_METHODS = ['cash', 'bank', 'mpesa', 'tigo_pesa', 'airtel_money', 'halopesa', 'other'];

    public function up(): void
    {
        $db = DB::connection($this->connection);

        $db->transaction(function () use ($db) {
            $db->getSchemaBuilder()->create('subscription_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
                $table->string('type', 20);
                $table->foreignId('plan_id')->nullable()->constrained('plans')->restrictOnDelete();
                $table->string('billing_cycle', 10)->nullable();
                $table->string('addon_type', 10)->nullable();
                $table->integer('addon_quantity')->nullable();
                $table->date('period_start');
                $table->date('period_end');
                $table->decimal('amount', 12, 2)->default(0);
                $table->string('payment_method', 20)->nullable();
                $table->string('payment_reference', 100)->nullable();
                $table->date('paid_at')->nullable();
                $table->text('note')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamp('voided_at')->nullable();
                $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->text('void_reason')->nullable();
                $table->timestamps();

                $table->index(['business_id', 'voided_at']);
            });

            $checks = [
                'type_check' => 'type IN '.$this->in(self::TYPES),
                'billing_cycle_check' => 'billing_cycle IS NULL OR billing_cycle IN '.$this->in(self::BILLING_CYCLES),
                'addon_type_check' => 'addon_type IS NULL OR addon_type IN '.$this->in(self::ADDON_TYPES),
                'payment_method_check' => 'payment_method IS NULL OR payment_method IN '.$this->in(self::PAYMENT_METHODS),
                'subscription_plan_check' => "type <> 'subscription' OR (plan_id IS NOT NULL AND billing_cycle IS NOT NULL)",
                'extension_note_check' => "type <> 'extension' OR note IS NOT NULL",
                'period_check' => 'period_end >= period_start',
                'amount_check' => 'amount >= 0',
            ];
            foreach ($checks as $name => $expression) {
                $db->statement("ALTER TABLE subscription_entries ADD CONSTRAINT subscription_entries_{$name} CHECK ({$expression})");
            }

            $role = '"'.str_replace('"', '""', config('database.connections.pgsql.username')).'"';
            $db->statement("GRANT SELECT, INSERT, UPDATE ON subscription_entries TO {$role}");
            $db->statement("GRANT USAGE, SELECT ON SEQUENCE subscription_entries_id_seq TO {$role}");
        });
    }

    public function down(): void
    {
        DB::connection($this->connection)->getSchemaBuilder()->dropIfExists('subscription_entries');
    }

    private function in(array $values): string
    {
        return "('".implode("', '", $values)."')";
    }
};
