<?php

namespace App\Services\Sales;

use App\Models\Business;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Service;
use App\Models\ServiceMaterial;
use App\Models\StockMovement;
use App\Models\User;
use App\Rules\Quantity;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\PriceBook;
use App\Support\StockLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes a sale: its product lines (base units or packs, wholesale tier, cost at the latest cost
 * or, for stationery, the weighted average), its stationery service lines (materials taken once,
 * costed at the average), and the stock movements. Used by POST /sales and by a customer order
 * when it is completed.
 *
 * $data is the validated sale (items, services, location_id, client_id, payment_method,
 * sale_date, discount_amount). Options:
 * - wholesale (bool, default true): the wholesale_tier module is on.
 * - location_id (int): the shop, overriding the user's (a customer order's shop).
 * Stationery lines take bulk and customer prices for the sale's client (PriceBook: the lowest applies).
 * - exact_prices (bool): the unit_price given on each line is the price, with no cost floor; a
 *   service line keeps its price even if the service has since been switched off (an order that
 *   was quoted earlier).
 * - customer_order_id (int): the order this sale completes; it is then not money in.
 */
final class RecordSale
{
    public function record(User $user, array $data, array $options = []): Sale
    {
        $wholesale = $options['wholesale'] ?? true;
        $exact = (bool) ($options['exact_prices'] ?? false);

        return DB::transaction(function () use ($user, $data, $options, $wholesale, $exact) {
            // Products sold, and the materials the services sold will use.
            $serviceIds = array_column($data['services'] ?? [], 'service_id');
            StockLock::shared([
                ...array_column($data['items'] ?? [], 'product_id'),
                ...($serviceIds === [] ? [] : ServiceMaterial::whereIn('service_id', $serviceIds)->pluck('product_id')->all()),
            ]);

            // Admin can target any location; sellers are bound to their own location.
            $locationId = $options['location_id'] ?? (($user->role === 'admin' && ! empty($data['location_id']))
                ? $data['location_id']
                : $user->location_id);

            $totalAmount = '0';
            $itemsToInsert = [];
            // Stationery costs a sale at the weighted average; retail keeps the latest purchase cost.
            $stationery = Permissions::businessType((int) $user->business_id) === 'stationery';
            // Stationery bulk and customer prices (the lowest applies); none elsewhere.
            $book = $stationery ? new PriceBook(isset($data['client_id']) ? (int) $data['client_id'] : null) : null;

            foreach ($data['items'] ?? [] as $item) {
                $product = Product::findOrFail($item['product_id']);
                $quantity = Quantity::normalize($item['quantity']);
                $unitCost = $stationery ? $product->stationeryCost() : $product->latest_cost;
                $costFloor = $exact ? 0.0 : (float) ($unitCost ?? 0);
                if (($item['unit'] ?? null) === 'pack') {
                    if (! $product->hasPack()) {
                        throw ValidationException::withMessages(['items' => "{$product->name} has no pack: sell it in single units."]);
                    }
                    // N packs = N × size base units, at the pack price (or the price sent, per pack) per base unit.
                    $quantity = Quantity::normalize(bcmul($quantity, (string) $product->pack_size, 3));
                    $priceTier = 'retail';
                    $defaultPrice = $book
                        ? bcdiv($book->product($product, '1', true, $wholesale)['price'], (string) $product->pack_size, 2)
                        : $product->packUnitPrice();
                    if (isset($item['unit_price']) && $item['unit_price'] !== null) {
                        $item['unit_price'] = bcdiv((string) $item['unit_price'], (string) $product->pack_size, 2);
                    }
                } else {
                    $priceTier = $wholesale ? $product->priceTierFor($quantity) : 'retail';
                    $defaultPrice = $wholesale ? $product->priceFor($quantity) : $product->retail_price;
                    if ($book) {
                        $best = $book->product($product, $quantity, false, $wholesale);
                        $defaultPrice = $best['price'];
                        $priceTier = $best['source'] === 'wholesale' ? 'wholesale' : 'retail';
                    }
                }
                $unitPrice = (isset($item['unit_price']) && $item['unit_price'] !== null)
                    ? max((float) $item['unit_price'], $costFloor)
                    : $defaultPrice;
                $lineTotal = Money::lineTotal((string) $unitPrice, $quantity);
                $totalAmount = bcadd($totalAmount, $lineTotal, 2);

                $itemsToInsert[] = [
                    'product_id' => $item['product_id'],
                    'batch_id' => $item['batch_id'] ?? null,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $unitCost,
                    'price_tier' => $priceTier,
                ];
            }

            $serviceLines = [];
            if ($serviceIds !== []) {
                if (! $stationery) {
                    throw ValidationException::withMessages(['services' => 'Services are sold by stationery businesses only.']);
                }
                $off = Service::activitiesOff(Business::findOrFail($user->business_id));
                foreach ($data['services'] as $i => $line) {
                    $serviceLines[] = $this->priceServiceLine($line, $i, $off, $exact, $book);
                    $totalAmount = bcadd($totalAmount, end($serviceLines)['line_total'], 2);
                }
            }

            $discount = $data['discount_amount'] ?? 0;

            $sale = Sale::create([
                'location_id' => $locationId,
                'sold_by' => $user->id,
                'client_id' => $data['client_id'] ?? null,
                'payment_method' => $data['payment_method'],
                'total_amount' => bcsub($totalAmount, (string) $discount, 2),
                'discount_amount' => $discount,
                'sale_date' => $data['sale_date'],
                'customer_order_id' => $options['customer_order_id'] ?? null,
            ]);

            foreach ($itemsToInsert as $itemData) {
                $sale->items()->create($itemData);

                StockMovement::create([
                    'product_id' => $itemData['product_id'],
                    'location_id' => $locationId,
                    'movement_type' => 'sale',
                    'quantity' => bcmul($itemData['quantity'], '-1', 3),
                    'reference_type' => 'sale',
                    'reference_id' => $sale->id,
                    'batch_id' => $itemData['batch_id'],
                    'unit_cost' => $itemData['unit_cost'],
                    'performed_by' => $user->id,
                ]);
            }

            // Service lines: the recipe's materials leave the shop's stock once, linked to the line.
            foreach ($serviceLines as $line) {
                $saleService = $sale->serviceLines()->create($line['row']);
                foreach ($line['materials'] as $m) {
                    StockMovement::create([
                        'product_id' => $m['product_id'],
                        'location_id' => $locationId,
                        'movement_type' => 'service_use',
                        'quantity' => bcmul($m['quantity'], '-1', 3),
                        'reference_type' => 'sale_service',
                        'reference_id' => $saleService->id,
                        'unit_cost' => $m['unit_cost'],
                        'performed_by' => $user->id,
                    ]);
                }
            }

            return $sale;
        });
    }

    /**
     * A service line priced at the service's fixed price (or, with $exact, the price on the line),
     * with the materials its recipe uses and their cost at the weighted average.
     *
     * @param  list<string>  $off  activities switched off
     * @return array{row: array<string, mixed>, line_total: string, materials: list<array{product_id: int, quantity: string, unit_cost: string}>}
     */
    private function priceServiceLine(array $line, int $i, array $off, bool $exact, ?PriceBook $book = null): array
    {
        $service = Service::with('materials.product')->findOrFail($line['service_id']);
        if (! $exact && (! $service->is_active || in_array($service->activity, $off, true))) {
            throw ValidationException::withMessages(["services.{$i}.service_id" => "{$service->name} is not on sale."]);
        }
        $units = (string) (int) $line['quantity'];
        $price = $exact && isset($line['unit_price'])
            ? (string) $line['unit_price']
            : ($book ? $book->service($service, (int) $units)['price'] : (string) $service->price);
        // Duplex only matters when the recipe has per-sheet paper.
        $duplex = (bool) ($line['duplex'] ?? false) && $service->materials->contains(fn ($m) => $m->per_sheet);

        $materials = [];
        $materialCost = '0';
        foreach ($service->materials as $m) {
            $quantity = $m->usedFor($units, $duplex);
            $unitCost = $m->product->stationeryCost();
            $materialCost = bcadd($materialCost, bcmul($quantity, $unitCost, 4), 4);
            $materials[] = ['product_id' => $m->product_id, 'quantity' => $quantity, 'unit_cost' => $unitCost];
        }

        return [
            'row' => [
                'service_id' => $service->id,
                'quantity' => $units,
                'duplex' => $duplex,
                'unit_price' => $price,
                'material_cost' => bcadd($materialCost, '0.005', 2),
            ],
            'line_total' => Money::lineTotal($price, $units),
            'materials' => $materials,
        ];
    }
}
