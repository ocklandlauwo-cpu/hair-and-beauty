<?php

namespace App\Support;

use App\Models\CustomerPrice;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServicePriceTier;

/**
 * Stationery bulk and customer prices (P2-5): a line takes the LOWEST of
 * - the normal price (a service's price; a product's retail, wholesale-by-quantity or pack price),
 * - a service's bulk tier for the quantity (the highest tier whose minimum the quantity reaches),
 * - the client's agreed price (a product's is per single unit, so a pack is that × the pack size).
 *
 * Every price returned says where it came from: standard, wholesale, bulk or customer.
 */
final class PriceBook
{
    /** @var array{products: array<int, string>, services: array<int, string>}|null */
    private ?array $customer = null;

    public function __construct(private readonly ?int $clientId) {}

    /** @return array{price: string, source: string, label: string} */
    public function service(Service $service, int $units): array
    {
        $best = ['price' => (string) $service->price, 'source' => 'standard', 'label' => 'standard'];
        $tier = ServicePriceTier::where('service_id', $service->id)->where('min_quantity', '<=', $units)
            ->orderByDesc('min_quantity')->first();
        if ($tier !== null && bccomp((string) $tier->price, $best['price'], 2) < 0) {
            $best = ['price' => (string) $tier->price, 'source' => 'bulk', 'label' => "bulk {$tier->min_quantity}+"];
        }
        $agreed = $this->customerPrices()['services'][$service->id] ?? null;
        if ($agreed !== null && bccomp($agreed, $best['price'], 2) < 0) {
            $best = ['price' => $agreed, 'source' => 'customer', 'label' => 'customer price'];
        }

        return $best;
    }

    /**
     * The price of one line unit (a single unit, or one pack when $pack).
     *
     * @return array{price: string, source: string, label: string}
     */
    public function product(Product $product, string $quantity, bool $pack, bool $wholesale): array
    {
        if ($pack) {
            $best = ['price' => (string) $product->pack_price, 'source' => 'standard', 'label' => 'pack price'];
        } else {
            $isWholesale = $wholesale && $product->priceTierFor($quantity) === 'wholesale';
            $best = [
                'price' => (string) ($isWholesale ? $product->wholesale_price : $product->retail_price),
                'source' => $isWholesale ? 'wholesale' : 'standard',
                'label' => $isWholesale ? 'wholesale' : 'standard',
            ];
        }
        $agreed = $this->customerPrices()['products'][$product->id] ?? null;
        if ($agreed !== null) {
            $agreedLine = $pack ? bcmul($agreed, (string) $product->pack_size, 2) : $agreed;
            if (bccomp($agreedLine, $best['price'], 2) < 0) {
                $best = ['price' => $agreedLine, 'source' => 'customer', 'label' => 'customer price'];
            }
        }

        return $best;
    }

    /** @return array{products: array<int, string>, services: array<int, string>} */
    private function customerPrices(): array
    {
        if ($this->customer === null) {
            $this->customer = ['products' => [], 'services' => []];
            if ($this->clientId !== null) {
                foreach (CustomerPrice::where('client_id', $this->clientId)->get() as $p) {
                    $p->product_id !== null
                        ? $this->customer['products'][$p->product_id] = (string) $p->price
                        : $this->customer['services'][$p->service_id] = (string) $p->price;
                }
            }
        }

        return $this->customer;
    }
}
