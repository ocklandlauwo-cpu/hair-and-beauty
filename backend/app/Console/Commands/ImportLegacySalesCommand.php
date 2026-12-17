<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports the old system's sales lines (a phpMyAdmin dump of tbl_sell_products) as sales history.
 *
 * - Keeps the lines of one legacy shop (--legacy-shop), the mapped sellers (--map seller_id=shop name)
 *   and status ON, with a quantity above zero.
 * - Matches tbl_items names (from --items-file) to the business's products by name, ignoring case
 *   and repeated spaces. Unmatched lines are skipped and listed.
 * - One legacy line = one sale with one item. Unit price = cost + profit / quantity (2 dp); unit cost =
 *   legacy cost; price tier retail; one payment method (--payment-method, default cash).
 * - Sold by the shop's only active seller, else the business's first active admin.
 * - History only: no stock movement is written, so current stock does not change.
 * - Dry run unless --commit. A committed import is recorded in settings.legacy_sales_import and the
 *   command refuses to run again for that business (sale items cannot be deleted).
 */
class ImportLegacySalesCommand extends Command
{
    protected $signature = 'sales:import-legacy
        {--business= : Business slug}
        {--file= : Path to the tbl_sell_products SQL dump}
        {--items-file= : Path to a SQL dump holding tbl_items (the full legacy database dump)}
        {--legacy-shop=3 : Legacy shop_id to import}
        {--map=* : legacy seller_id=shop name, e.g. 4=GOBA (repeat per seller)}
        {--payment-method=cash : Payment method code for every imported sale}
        {--commit : Write the sales (otherwise a dry run)}';

    protected $description = 'Import legacy sales lines (tbl_sell_products) as sales history, without touching stock';

    public function handle(): int
    {
        try {
            return $this->import();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function import(): int
    {
        $commit = (bool) $this->option('commit');
        $business = Business::where('slug', (string) $this->option('business'))->first()
            ?? throw new RuntimeException('No business with slug "'.$this->option('business').'".');
        if (! empty($business->settings['legacy_sales_import'])) {
            throw new RuntimeException("Legacy sales were already imported for {$business->name} on "
                .$business->settings['legacy_sales_import']['at'].'. Nothing was changed.');
        }

        $sellerMap = $this->sellerMap();
        $legacyShop = (string) $this->option('legacy-shop');
        $lines = self::rows($this->readFile('file'), 'tbl_sell_products');
        $items = collect(self::rows($this->readFile('items-file'), 'tbl_items'))
            ->mapWithKeys(fn (array $r) => [(int) $r['Item_id'] => (string) $r['Item_name']]);

        $kept = array_values(array_filter($lines, fn (array $r) => (string) $r['shop_id'] === $legacyShop
            && isset($sellerMap[(string) $r['seller_id']])
            && strtoupper((string) $r['status']) === 'ON'
            && (float) $r['Quantity'] > 0));

        return BusinessContext::run($business, function () use ($business, $commit, $sellerMap, $lines, $kept, $items, $legacyShop) {
            $method = (string) $this->option('payment-method');
            if (! PaymentMethod::byCode()->has($method)) {
                throw new RuntimeException("Payment method \"{$method}\" does not exist for {$business->name}.");
            }

            $shops = $this->resolveShops($sellerMap);
            $soldBy = $this->resolveSellers($shops);
            $products = Product::query()->get(['id', 'name'])
                ->groupBy(fn (Product $p) => self::key($p->name));

            $plan = [];
            $unmatched = [];
            foreach ($kept as $r) {
                $name = $items->get((int) $r['Item_id']);
                $matches = $name === null ? collect() : $products->get(self::key($name), collect());
                if ($matches->count() !== 1) {
                    $label = $name ?? "item #{$r['Item_id']} (no name)";
                    $label .= $matches->count() > 1 ? ' (several products have this name)' : '';
                    $unmatched[$label] = ($unmatched[$label] ?? 0) + 1;

                    continue;
                }
                $qty = (float) $r['Quantity'];
                $cost = round((float) $r['Cost_price'], 2);
                $price = round((float) $r['Cost_price'] + (float) ($r['Profit'] ?? 0) / $qty, 2);
                $location = $shops[(string) $r['seller_id']];
                $plan[] = [
                    'location_id' => $location->id,
                    'sold_by' => $soldBy[$location->id]->id,
                    'product_id' => $matches->first()->id,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'unit_cost' => $cost,
                    'total' => round($qty * $price, 2),
                    'sale_date' => (string) $r['Created_date'],
                ];
            }

            $this->report($business, $commit, count($lines), $legacyShop, $kept, $plan, $unmatched, $shops, $soldBy);
            if (! $commit) {
                return self::SUCCESS;
            }
            if ($plan === []) {
                throw new RuntimeException('Nothing to import.');
            }

            DB::transaction(function () use ($plan, $method, $business) {
                // Re-checked under the business row lock: two runs at once cannot both import.
                $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
                if (! empty($business->settings['legacy_sales_import'])) {
                    throw new RuntimeException("Legacy sales were already imported for {$business->name}. Nothing was changed.");
                }
                $now = now();
                foreach (array_chunk($plan, 500) as $chunk) {
                    foreach ($chunk as $p) {
                        $saleId = DB::table('sales')->insertGetId([
                            'business_id' => $business->id,
                            'location_id' => $p['location_id'],
                            'sold_by' => $p['sold_by'],
                            'payment_method' => $method,
                            'total_amount' => $p['total'],
                            'discount_amount' => 0,
                            'is_reverted' => false,
                            'sale_date' => $p['sale_date'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        DB::table('sale_items')->insert([
                            'business_id' => $business->id,
                            'sale_id' => $saleId,
                            'product_id' => $p['product_id'],
                            'quantity' => $p['quantity'],
                            'unit_price' => $p['unit_price'],
                            'unit_cost' => $p['unit_cost'],
                            'price_tier' => 'retail',
                            'created_at' => $now,
                        ]);
                    }
                }
                // Platform table (no RLS): marks the import done, so it cannot run twice.
                $settings = $business->settings ?? [];
                $settings['legacy_sales_import'] = [
                    'at' => $now->toDateTimeString(),
                    'sales' => count($plan),
                    'file' => basename((string) $this->option('file')),
                    'sha256' => hash_file('sha256', (string) $this->option('file')),
                ];
                $business->settings = $settings;
                $business->save();
            });

            $this->info('Imported '.count($plan).' sales for '.$business->name.'. Stock was not changed.');

            return self::SUCCESS;
        });
    }

    /** @return array<string, string> legacy seller_id => shop name */
    private function sellerMap(): array
    {
        $map = [];
        foreach ((array) $this->option('map') as $entry) {
            if (! preg_match('/^\s*(\d+)\s*=\s*(.+?)\s*$/', (string) $entry, $m)) {
                throw new RuntimeException("--map \"{$entry}\" must look like 4=GOBA.");
            }
            $map[$m[1]] = $m[2];
        }
        if ($map === []) {
            throw new RuntimeException('Give at least one --map seller_id=shop name.');
        }

        return $map;
    }

    /**
     * Each mapped name must match exactly one active shop: by full name (any case), else as part of
     * the name ("GOBA" matches "SHOP GOBA").
     *
     * @return array<string, Location> legacy seller_id => shop
     */
    private function resolveShops(array $sellerMap): array
    {
        $shops = Location::where('type', 'shop')->where('is_active', true)->get(['id', 'name']);
        $out = [];
        foreach ($sellerMap as $sellerId => $name) {
            $want = self::key($name);
            $found = $shops->filter(fn (Location $l) => self::key($l->name) === $want);
            if ($found->isEmpty()) {
                $found = $shops->filter(fn (Location $l) => str_contains(self::key($l->name), $want));
            }
            if ($found->count() !== 1) {
                throw new RuntimeException("Shop \"{$name}\" (seller {$sellerId}) matches {$found->count()} active shops; "
                    .'expected exactly 1. Shops: '.$shops->pluck('name')->implode(', ').'. Nothing was changed.');
            }
            $out[$sellerId] = $found->first();
        }

        return $out;
    }

    /** @return array<int, User> location id => user the sales are recorded under */
    private function resolveSellers(array $shops): array
    {
        $admin = User::where('role', 'admin')->where('is_active', true)->orderBy('id')->first()
            ?? throw new RuntimeException('The business has no active admin. Nothing was changed.');
        $out = [];
        foreach ($shops as $location) {
            $sellers = User::where('role', 'seller')->where('is_active', true)->where('location_id', $location->id)->get();
            $out[$location->id] = $sellers->count() === 1 ? $sellers->first() : $admin;
        }

        return $out;
    }

    private function report(Business $business, bool $commit, int $total, string $legacyShop, array $kept, array $plan, array $unmatched, array $shops, array $soldBy): void
    {
        $this->line(($commit ? 'COMMIT' : 'DRY RUN (nothing is written; add --commit to import)').' for '.$business->name);
        $this->line("Lines in file: {$total}. Kept (legacy shop {$legacyShop}, mapped sellers, status ON, quantity > 0): ".count($kept).'.');
        $this->line('Lines to import: '.count($plan).'. Skipped (no matching product): '.array_sum($unmatched).'.');
        if ($plan !== []) {
            $dates = array_column($plan, 'sale_date');
            $this->line('Dates: '.min($dates).' to '.max($dates).'.');
        }

        $rows = [];
        foreach ($shops as $sellerId => $location) {
            $mine = array_filter($plan, fn ($p) => $p['location_id'] === $location->id);
            $rows[] = [$sellerId, $location->name, $soldBy[$location->id]->name, count($mine), number_format(array_sum(array_column($mine, 'total')), 2)];
        }
        $this->table(['Legacy seller', 'Shop', 'Recorded as sold by', 'Sales', 'Revenue (TZS)'], $rows);

        if ($unmatched !== []) {
            arsort($unmatched);
            $this->warn('Legacy items with no matching product (skipped):');
            $this->table(['Legacy item', 'Lines'], collect($unmatched)->map(fn ($n, $name) => [$name, $n])->values()->all());
        }
    }

    private function readFile(string $option): string
    {
        $path = (string) $this->option($option);
        if ($path === '' || ! is_file($path)) {
            throw new RuntimeException("--{$option} \"{$path}\" is not a file.");
        }

        return (string) file_get_contents($path);
    }

    /** Name key: lower case, spaces collapsed, trimmed. */
    private static function key(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * The rows of every `INSERT INTO \`$table\` (cols) VALUES (...), (...);` in a MySQL dump, as
     * column => value (NULL as null, numbers and strings as strings).
     *
     * @return list<array<string, ?string>>
     */
    public static function rows(string $sql, string $table): array
    {
        $out = [];
        $head = 'INSERT INTO `'.$table.'` (';
        $offset = 0;
        while (($start = strpos($sql, $head, $offset)) !== false) {
            $colsEnd = strpos($sql, ') VALUES', $start);
            if ($colsEnd === false) {
                break;
            }
            $cols = array_map(fn ($c) => trim($c, " `\n\r\t"), explode(',', substr($sql, $start + strlen($head), $colsEnd - $start - strlen($head))));
            [$tuples, $offset] = self::tuples($sql, $colsEnd + strlen(') VALUES'));
            foreach ($tuples as $values) {
                if (count($values) !== count($cols)) {
                    throw new RuntimeException("A {$table} row has ".count($values).' values for '.count($cols).' columns.');
                }
                $out[] = array_combine($cols, $values);
            }
        }

        return $out;
    }

    /** @return array{0: list<list<?string>>, 1: int} the tuples up to the closing ';' and the offset after it */
    private static function tuples(string $sql, int $i): array
    {
        $tuples = [];
        $len = strlen($sql);
        $row = null;
        $value = '';
        $quoted = false;
        $wasQuoted = false;
        while ($i < $len) {
            $ch = $sql[$i];
            if ($quoted) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $next = $sql[$i + 1];
                    $value .= match ($next) {
                        'n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0", default => $next
                    };
                    $i += 2;

                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $value .= "'";
                        $i += 2;

                        continue;
                    }
                    $quoted = false;
                    $i++;

                    continue;
                }
                $value .= $ch;
                $i++;

                continue;
            }
            if ($row === null) {
                if ($ch === '(') {
                    $row = [];
                    $value = '';
                    $wasQuoted = false;
                } elseif ($ch === ';') {
                    return [$tuples, $i + 1];
                }
                $i++;

                continue;
            }
            if ($ch === "'") {
                // Only the separator's whitespace can precede the opening quote: drop it.
                $value = '';
                $quoted = true;
                $wasQuoted = true;
            } elseif ($ch === ',' || $ch === ')') {
                $text = $wasQuoted ? $value : trim($value);
                $row[] = (! $wasQuoted && strtoupper($text) === 'NULL') ? null : $text;
                $value = '';
                $wasQuoted = false;
                if ($ch === ')') {
                    $tuples[] = $row;
                    $row = null;
                }
            } else {
                $value .= $ch;
            }
            $i++;
        }

        return [$tuples, $len];
    }
}
