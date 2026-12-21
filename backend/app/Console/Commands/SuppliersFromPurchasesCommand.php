<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Supplier;
use App\Support\BusinessContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Turns the supplier names typed on a business's past purchases into suppliers (Settings →
 * Suppliers) and links those purchases to them.
 *
 * - Names are grouped ignoring letter case and extra spaces ("Wawa  cosmetics" = "WAWA COSMETICS").
 * - --merge="Daniel kwayu cosmetics=Kwayu cosmetics" folds one name into another (repeatable).
 * - A group's supplier takes the merge target as written, else the spelling used most often
 *   (on a tie, the one typed first).
 *   An existing supplier of that name is reused; otherwise one is created.
 * - Linked purchases get supplier_id, and supplier_name set to the supplier's name.
 * - Only purchases without a supplier_id are touched; running it again changes nothing.
 * - Dry run unless --commit. Everything happens in one transaction.
 */
class SuppliersFromPurchasesCommand extends Command
{
    protected $signature = 'suppliers:from-purchases
        {--business= : The business slug}
        {--merge=* : "From name=To name": fold a typed name into another (repeatable)}
        {--commit : Write the suppliers and links (otherwise a dry run)}';

    protected $description = "Create suppliers from the names typed on a business's purchases and link the purchases";

    public function handle(): int
    {
        $business = Business::where('slug', (string) $this->option('business'))->first()
            ?? throw new RuntimeException('No business with slug "'.$this->option('business').'".');
        $commit = (bool) $this->option('commit');
        $merges = $this->merges();

        return BusinessContext::run($business, function () use ($business, $commit, $merges) {
            $rows = DB::table('purchases')->whereNull('supplier_id')
                ->whereNotNull('supplier_name')->whereRaw("trim(supplier_name) <> ''")
                ->groupBy('supplier_name')->selectRaw('supplier_name, count(*) AS n, min(id) AS first_id')
                ->orderByDesc('n')->orderBy('first_id')->get();

            // key (normalised canonical name) → [name, variants => [typed => count]]
            $groups = [];
            foreach ($rows as $row) {
                $typed = (string) $row->supplier_name;
                $key = self::norm($typed);
                $target = $merges[$key] ?? null;
                $groupKey = $target !== null ? self::norm($target) : $key;
                $groups[$groupKey]['target'] ??= $target;
                $groups[$groupKey]['variants'][$typed] = (int) $row->n;
            }
            foreach ($merges as $from => $to) {
                if (! collect($groups)->contains(fn ($g) => collect(array_keys($g['variants']))->contains(fn ($v) => self::norm($v) === $from))) {
                    $this->warn("No purchase has the name \"{$from}\" (merge into \"{$to}\" skipped).");
                }
            }
            if ($groups === []) {
                $this->info("{$business->name}: no purchases with a typed supplier name to link.");

                return self::SUCCESS;
            }

            $this->line(($commit ? 'COMMIT' : 'DRY RUN (nothing is written; add --commit to apply)')." for {$business->name}");
            $table = [];
            $plan = [];
            foreach ($groups as $key => $g) {
                // Rows came most used first (ties: typed first), so the first variant is the spelling to keep.
                $name = $g['target'] ?? self::tidy((string) array_key_first($g['variants']));
                $existing = Supplier::whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
                $plan[] = ['name' => $existing?->name ?? $name, 'existing' => $existing, 'variants' => array_keys($g['variants'])];
                $table[] = [$existing?->name ?? $name, $existing ? 'existing' : 'new', implode(' | ', array_keys($g['variants'])), array_sum($g['variants'])];
            }
            usort($table, fn ($a, $b) => strcasecmp($a[0], $b[0]));
            $this->table(['Supplier', 'Record', 'Typed as', 'Purchases'], $table);

            if (! $commit) {
                return self::SUCCESS;
            }
            DB::transaction(function () use ($plan) {
                foreach ($plan as $p) {
                    $supplier = $p['existing'] ?? Supplier::create(['name' => $p['name'], 'is_active' => true]);
                    DB::table('purchases')->whereNull('supplier_id')->whereIn('supplier_name', $p['variants'])
                        ->update(['supplier_id' => $supplier->id, 'supplier_name' => $supplier->name, 'updated_at' => now()]);
                }
            });
            $this->info('Done: '.count($plan).' suppliers, '.array_sum(array_column($table, 3)).' purchases linked.');

            return self::SUCCESS;
        });
    }

    /** @return array<string, string> normalised from-name → to-name as written */
    private function merges(): array
    {
        $out = [];
        foreach ((array) $this->option('merge') as $entry) {
            $parts = explode('=', (string) $entry, 2);
            if (count($parts) !== 2 || self::tidy($parts[0]) === '' || self::tidy($parts[1]) === '') {
                throw new RuntimeException("--merge must be \"From name=To name\", got \"{$entry}\".");
            }
            $out[self::norm($parts[0])] = self::tidy($parts[1]);
        }

        return $out;
    }

    private static function tidy(string $name): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $name));
    }

    private static function norm(string $name): string
    {
        return mb_strtolower(self::tidy($name));
    }
}
