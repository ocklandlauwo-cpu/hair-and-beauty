<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Project 4, Task 5: per-business payment methods take over from the fixed list.
 *
 * - payment_methods: a method name is unique per business ignoring case (unique index on
 *   (business_id, lower(name))), and a code is lowercase letters, digits and underscores.
 * - bank_deposits.channel: a deposit is now verified per payment method code (or 'saloon'), so the
 *   fixed CHECK (cash, nmb, mobile, saloon) is dropped and the column widens to varchar(30) like
 *   payment_methods.code. Validation (an active method code of the business) takes over. Existing
 *   'cash' and 'nmb' rows already are method codes; a pre-existing 'mobile' row (all mobile money
 *   methods of that shop-day) stays as it is and is shown as a legacy channel.
 *
 * Preflight-before-change: up() and down() check everything they depend on before the first
 * statement, and run in one transaction.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_owner';

    private const OLD_CHANNELS = ['cash', 'nmb', 'mobile', 'saloon'];

    private const CODE_PATTERN = '^[a-z0-9_]+$';

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    public function up(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $problems = [];
            if (! $this->constraintExists($db, 'bank_deposits', 'bank_deposits_channel_check')) {
                $problems[] = 'bank_deposits_channel_check is missing.';
            }
            if ($this->constraintExists($db, 'bank_deposits', 'bank_deposits_channel_format_check')) {
                $problems[] = 'bank_deposits_channel_format_check already exists.';
            }
            if ($this->constraintExists($db, 'payment_methods', 'payment_methods_code_format_check')) {
                $problems[] = 'payment_methods_code_format_check already exists.';
            }
            if ($db->selectOne("SELECT 1 AS x FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'payment_methods_business_name_unique'")) {
                $problems[] = 'payment_methods_business_name_unique already exists.';
            }
            $dupes = $db->select('SELECT business_id, lower(name) AS name FROM payment_methods GROUP BY 1, 2 HAVING count(*) > 1');
            if ($dupes !== []) {
                $problems[] = 'payment method names repeat within a business: '.implode(', ', array_map(fn ($d) => "{$d->business_id}/{$d->name}", $dupes)).'.';
            }
            $badCodes = $db->select('SELECT DISTINCT code FROM payment_methods WHERE code !~ ?', [self::CODE_PATTERN]);
            if ($badCodes !== []) {
                $problems[] = 'payment method codes outside '.self::CODE_PATTERN.': '.implode(', ', array_column($badCodes, 'code')).'.';
            }
            $this->abortOn($problems, 'up');

            $db->statement('CREATE UNIQUE INDEX payment_methods_business_name_unique ON payment_methods (business_id, lower(name))');
            $db->statement("ALTER TABLE payment_methods ADD CONSTRAINT payment_methods_code_format_check CHECK (code ~ '".self::CODE_PATTERN."')");

            $db->statement('ALTER TABLE bank_deposits DROP CONSTRAINT bank_deposits_channel_check');
            $db->statement('ALTER TABLE bank_deposits ALTER COLUMN channel TYPE varchar(30)');
            $db->statement("ALTER TABLE bank_deposits ADD CONSTRAINT bank_deposits_channel_format_check CHECK (channel ~ '".self::CODE_PATTERN."')");
        });
    }

    public function down(): void
    {
        $db = $this->db();

        $db->transaction(function () use ($db) {
            $problems = [];
            foreach (['bank_deposits' => 'bank_deposits_channel_format_check', 'payment_methods' => 'payment_methods_code_format_check'] as $table => $name) {
                if (! $this->constraintExists($db, $table, $name)) {
                    $problems[] = "{$name} is missing.";
                }
            }
            if (! $db->selectOne("SELECT 1 AS x FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'payment_methods_business_name_unique'")) {
                $problems[] = 'payment_methods_business_name_unique is missing.';
            }
            $badChannels = $db->table('bank_deposits')->whereNotIn('channel', self::OLD_CHANNELS)->distinct()->pluck('channel')->all();
            if ($badChannels !== []) {
                $problems[] = 'bank deposits use channels outside '.implode(', ', self::OLD_CHANNELS).': '.implode(', ', $badChannels).'.';
            }
            $this->abortOn($problems, 'down');

            $db->statement('ALTER TABLE bank_deposits DROP CONSTRAINT bank_deposits_channel_format_check');
            $db->statement('ALTER TABLE bank_deposits ALTER COLUMN channel TYPE varchar(10)');
            $db->statement("ALTER TABLE bank_deposits ADD CONSTRAINT bank_deposits_channel_check CHECK (channel IN ('cash', 'nmb', 'mobile', 'saloon'))");

            $db->statement('ALTER TABLE payment_methods DROP CONSTRAINT payment_methods_code_format_check');
            $db->statement('DROP INDEX payment_methods_business_name_unique');
        });
    }

    private function constraintExists(Connection $db, string $table, string $name): bool
    {
        return (bool) $db->selectOne('SELECT 1 AS x FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass', [$name, "public.{$table}"]);
    }

    /** @param list<string> $problems */
    private function abortOn(array $problems, string $direction): void
    {
        if ($problems !== []) {
            throw new RuntimeException("Preflight ({$direction}) failed, nothing was changed:\n- ".implode("\n- ", $problems));
        }
    }
};
