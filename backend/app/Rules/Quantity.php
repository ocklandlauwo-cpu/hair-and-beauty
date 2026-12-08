<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * A stock quantity: positive (or zero with $allowZero), at most 3 decimals, and whole when the
 * product is sold by the piece. Judged on the decimal text, never on a PHP float.
 *
 * $measure is a fixed measure, or a closure (string $attribute) returning the product's measure,
 * or ['measure' => ..., 'name' => ...] to name the product in the message. An unknown product
 * resolves to 'piece' (the exists rule on the product id reports it).
 */
final class Quantity implements ValidationRule
{
    /** @param \Closure|string|null $measure */
    public function __construct(private Closure|string|null $measure = null, private bool $allowZero = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $text = self::decimalText($value);
        if ($text === null) {
            $fail('The :attribute must be a number.');

            return;
        }

        $resolved = $this->measure instanceof Closure ? ($this->measure)($attribute) : $this->measure;
        $info = is_array($resolved) ? $resolved : ['measure' => $resolved];
        $measure = $info['measure'] ?? 'piece';
        $name = $info['name'] ?? ucfirst(str_replace('_', ' ', (string) preg_replace('/^.*\./', '', $attribute)));

        $sign = bccomp($text, '0', 10);
        if ($sign < 0 || ($sign === 0 && ! $this->allowZero)) {
            $fail($this->allowZero ? 'The :attribute must be zero or more.' : 'The :attribute must be more than zero.');

            return;
        }

        if (strlen(self::fraction($text)) > 3) {
            $fail("{$name}: up to 3 decimals.");

            return;
        }

        // numeric(12,3) holds at most 999,999,999.999.
        if (bccomp($text, '999999999.999', 3) > 0) {
            $fail("{$name}: too large.");

            return;
        }

        if (($measure ?? 'piece') === 'piece' && ! self::isWhole($text)) {
            $fail("{$name}: whole numbers only.");
        }
    }

    /** True when a numeric value has no fractional part (string inspection, no floats). */
    public static function isWhole(mixed $value): bool
    {
        $text = self::decimalText($value);

        return $text !== null && self::fraction($text) === '';
    }

    /** A validated quantity as a 3-decimal string ("0.125"), whatever JSON type it arrived as. */
    public static function normalize(mixed $value): string
    {
        return bcadd(self::decimalText($value) ?? '0', '0', 3);
    }

    /** A quantity for a message: "2.500" -> "2.5", "5.000" -> "5". */
    public static function display(string $quantity): string
    {
        return str_contains($quantity, '.') ? rtrim(rtrim($quantity, '0'), '.') : $quantity;
    }

    /** The value as plain decimal text ("-12.50"), or null when it is not a plain number. */
    private static function decimalText(mixed $value): ?string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                return null;
            }
            $value = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }
        if (! is_string($value)) {
            return null;
        }

        // Laravel's `numeric` accepts ".5" and "5."; normalise them to "0.5" and "5".
        $text = trim($value);
        if (! preg_match('/^-?(\d+\.?\d*|\.\d+)$/', $text)) {
            return null;
        }
        $text = preg_replace('/^(-?)\./', '${1}0.', $text);

        return rtrim($text, '.');
    }

    /** Fractional digits without trailing zeros ("2.500" -> "5"). */
    private static function fraction(string $text): string
    {
        $parts = explode('.', $text);

        return rtrim($parts[1] ?? '', '0');
    }

    /**
     * Measure resolver for repeated rows: items.3.quantity -> items.3.product_id -> that product.
     * One query for every product id in the request, memoised per resolver.
     */
    public static function forItems(string $productIdKey = 'product_id'): Closure
    {
        return self::resolver($productIdKey, function (array $ids): array {
            return self::productInfo($ids);
        });
    }

    /** items.2.quantity_received -> items.2.distribution_item_id -> that item's product. */
    public static function forDistributionItems(string $itemIdKey = 'distribution_item_id'): Closure
    {
        return self::resolver($itemIdKey, function (array $ids): array {
            $rows = DB::table('distribution_items')->whereIn('id', $ids)->pluck('product_id', 'id');
            $info = self::productInfo($rows->unique()->all());

            return $rows->map(fn ($productId) => $info[$productId] ?? null)->filter()->all();
        });
    }

    /** @param array<int, int|string> $ids @return array<int, array{measure: string, name: string}> */
    public static function productInfo(array $ids): array
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }

        return DB::table('products')->whereIn('id', $ids)->get(['id', 'measure', 'name'])
            ->mapWithKeys(fn ($p) => [(int) $p->id => ['measure' => $p->measure, 'name' => $p->name]])
            ->all();
    }

    private static function resolver(string $idKey, Closure $load): Closure
    {
        $cache = null;

        return function (string $attribute) use ($idKey, $load, &$cache) {
            $key = preg_replace('/[^.]+$/', $idKey, $attribute);

            if ($cache === null) {
                $wildcard = preg_replace('/\.\d+(?=\.|$)/', '.*', $key);
                $ids = Arr::flatten(Arr::wrap(data_get(request()->input(), $wildcard)));
                $cache = $load(array_values(array_filter($ids, 'is_scalar')));
            }

            $id = data_get(request()->input(), $key);

            return is_scalar($id) ? ($cache[(int) $id] ?? 'piece') : 'piece';
        };
    }
}
