<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Category;
use App\Models\Location;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\BusinessContext;
use App\Support\Permissions;
use App\Support\StockLock;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Product migration: bring existing products in (from an Excel sheet read in the browser, or typed),
 * each with its current stock at one store or shop.
 *
 * Row: name, category, quantity, purchase_price, wholesale_price, retail_price, wholesale_threshold.
 * - Empty quantity and prices are 0 (owner's rule); an empty wholesale quantity is the business
 *   default (0 would sell every unit at the wholesale price).
 * - A category is matched by name (letter case ignored), else created.
 * - A name that already exists is skipped and listed (owner's choice); a name twice in the file
 *   is an error.
 * - Stock is added as an opening adjustment at the chosen place, costed at the purchase price;
 *   the purchase price is also the product's latest and average cost.
 *
 * dry_run = true returns the preview and writes nothing. Importing needs products.manage,
 * products.set_prices and stock.adjust, fits the plan's product limit, and is all or nothing.
 */
class ProductMigrationController extends Controller
{
    private const PERMISSIONS = ['products.manage', 'products.set_prices', 'stock.adjust'];

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        foreach (self::PERMISSIONS as $key) {
            if (! $user->hasPermission($key)) {
                return Permissions::deniedResponse($key);
            }
        }
        $data = $request->validate([
            'dry_run' => ['required', 'boolean'],
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'rows' => ['required', 'array', 'min:1', 'max:2000'],
            'rows.*.name' => ['nullable', 'string', 'max:200'],
            'rows.*.category' => ['nullable', 'string', 'max:100'],
            'rows.*.quantity' => ['nullable'],
            'rows.*.purchase_price' => ['nullable'],
            'rows.*.wholesale_price' => ['nullable'],
            'rows.*.retail_price' => ['nullable'],
            'rows.*.wholesale_threshold' => ['nullable'],
        ]);
        $location = $this->location($data['location_id'] ?? null);
        $defaultThreshold = Business::find(BusinessContext::id())?->defaultWholesaleThreshold() ?? Business::DEFAULT_WHOLESALE_THRESHOLD;

        $existing = Product::query()->get(['id', 'name'])->keyBy(fn ($p) => mb_strtolower(trim($p->name)));
        $categories = Category::query()->get(['id', 'name'])->keyBy(fn ($c) => mb_strtolower(trim($c->name)));

        $rows = [];
        $seen = [];
        $newCategories = [];
        foreach ($data['rows'] as $i => $raw) {
            $row = $this->normalise($raw, $defaultThreshold);
            $row['line'] = $i + 1;
            $key = mb_strtolower($row['name']);
            if ($row['errors'] === []) {
                if (isset($seen[$key])) {
                    $row['errors'][] = "Same name as line {$seen[$key]}.";
                } elseif ($existing->has($key)) {
                    $row['status'] = 'skip';
                    $row['note'] = 'Already a product: skipped.';
                }
                $seen[$key] ??= $row['line'];
            }
            if ($row['errors'] !== []) {
                $row['status'] = 'error';
            }
            if ($row['status'] === 'new' && ! $categories->has(mb_strtolower($row['category']))) {
                // The first spelling is the one created (as the import does).
                $newCategories[mb_strtolower($row['category'])] ??= $row['category'];
            }
            $rows[] = $row;
        }

        $summary = [
            'location' => ['id' => $location->id, 'name' => $location->name, 'type' => $location->type],
            'new' => count(array_filter($rows, fn ($r) => $r['status'] === 'new')),
            'skipped' => count(array_filter($rows, fn ($r) => $r['status'] === 'skip')),
            'errors' => count(array_filter($rows, fn ($r) => $r['status'] === 'error')),
            'new_categories' => array_values($newCategories),
            'rows' => $rows,
        ];
        if ($data['dry_run']) {
            return response()->json(['data' => $summary]);
        }
        if ($summary['errors'] > 0) {
            return response()->json(['message' => "Fix the {$summary['errors']} line(s) with errors, then import again.", 'data' => $summary], 422);
        }
        if ($summary['new'] === 0) {
            throw ValidationException::withMessages(['rows' => 'Nothing to import: every product already exists.']);
        }

        $created = DB::transaction(function () use ($rows, $categories, $location, $user, $summary) {
            Entitlements::forUser($user)->lockAndAssertCanAdd('products', $summary['new']);
            $created = 0;
            foreach ($rows as $row) {
                if ($row['status'] !== 'new') {
                    continue;
                }
                $catKey = mb_strtolower($row['category']);
                $category = $categories->get($catKey) ?? Category::create(['name' => $row['category']]);
                $categories->put($catKey, $category);

                $product = Product::create([
                    'category_id' => $category->id,
                    'name' => $row['name'],
                    'wholesale_price' => $row['wholesale_price'],
                    'retail_price' => $row['retail_price'],
                    'wholesale_threshold' => $row['wholesale_threshold'],
                ]);
                // The purchase price is the cost now (also the stationery average).
                DB::table('products')->where('id', $product->id)->update(['latest_cost' => $row['purchase_price'], 'avg_cost' => $row['purchase_price']]);

                if (bccomp($row['quantity'], '0', 3) > 0) {
                    StockLock::shared([$product->id]);
                    StockMovement::create([
                        'product_id' => $product->id,
                        'location_id' => $location->id,
                        'movement_type' => 'adjustment',
                        'quantity' => $row['quantity'],
                        'reference_type' => 'adjustment',
                        'reference_id' => $user->id,
                        'unit_cost' => $row['purchase_price'],
                        'performed_by' => $user->id,
                        'notes' => 'Opening stock (product migration)',
                    ]);
                }
                $created++;
            }

            return $created;
        });

        return response()->json(['data' => ['created' => $created] + $summary], 201);
    }

    /** The place the stock is in: the one chosen, or the only active store/shop. */
    private function location(?int $id): Location
    {
        if ($id !== null) {
            return Location::findOrFail($id);
        }
        $places = Location::where('is_active', true)->limit(2)->get();
        if ($places->count() !== 1) {
            throw ValidationException::withMessages(['location_id' => 'Choose the store or shop where this stock is.']);
        }

        return $places->first();
    }

    /** @return array<string, mixed> the row with numbers as strings, status new, and its errors */
    private function normalise(array $raw, int $defaultThreshold): array
    {
        $text = fn ($v) => trim(preg_replace('/\s+/', ' ', (string) ($v ?? '')));
        $row = ['name' => $text($raw['name'] ?? ''), 'category' => $text($raw['category'] ?? ''), 'status' => 'new', 'note' => null, 'errors' => [], 'warnings' => []];
        if ($row['name'] === '') {
            $row['errors'][] = 'Product name is empty.';
        }
        if ($row['category'] === '') {
            $row['errors'][] = 'Category is empty.';
        }
        $number = function (string $field, string $label, int $scale) use ($raw, &$row): string {
            $value = $raw[$field] ?? null;
            $value = is_string($value) ? str_replace([',', ' '], '', trim($value)) : $value;
            if ($value === null || $value === '') {
                return number_format(0, $scale, '.', '');
            }
            if (! is_numeric($value) || (float) $value < 0) {
                $row['errors'][] = "{$label} must be a number of 0 or more.";

                return number_format(0, $scale, '.', '');
            }

            return number_format((float) $value, $scale, '.', '');
        };
        $row['quantity'] = $number('quantity', 'Stock quantity', 3);
        if (floor((float) $row['quantity']) != (float) $row['quantity']) {
            $row['errors'][] = 'Stock quantity must be a whole number.';
        }
        $row['purchase_price'] = $number('purchase_price', 'Purchasing price', 2);
        $row['wholesale_price'] = $number('wholesale_price', 'Wholesale price', 2);
        $row['retail_price'] = $number('retail_price', 'Retail price', 2);
        $threshold = $raw['wholesale_threshold'] ?? null;
        if ($threshold === null || trim((string) $threshold) === '' || (float) $threshold == 0.0) {
            $row['wholesale_threshold'] = $defaultThreshold;
            $row['warnings'][] = "Wholesale quantity empty: the default ({$defaultThreshold}) is used.";
        } elseif (! is_numeric($threshold) || (float) $threshold < 1 || floor((float) $threshold) != (float) $threshold) {
            $row['errors'][] = 'Wholesale quantity must be a whole number of 1 or more.';
            $row['wholesale_threshold'] = $defaultThreshold;
        } else {
            $row['wholesale_threshold'] = (int) $threshold;
        }
        if ((float) $row['retail_price'] == 0.0 || (float) $row['wholesale_price'] == 0.0) {
            $row['warnings'][] = 'A selling price is 0: set it before selling.';
        }

        return $row;
    }
}
