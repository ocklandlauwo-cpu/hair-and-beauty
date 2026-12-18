<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreSaleRequest;
use App\Models\Business;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleService;
use App\Models\Service;
use App\Models\ServiceMaterial;
use App\Models\StockMovement;
use App\Models\User;
use App\Rules\Quantity;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\StockLock;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleController extends Controller
{
    private const FIELDS = ['id', 'location_id', 'sold_by', 'client_id', 'payment_method',
        'total_amount', 'discount_amount', 'is_reverted', 'sale_date'];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Sale::class);

        $dateFrom = $request->query('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->query('date_to', now()->toDateString());

        $sales = Sale::with(['location:id,name', 'client:id,name'])
            ->when($request->query('location_id'), fn ($q, $v) => $q->where('location_id', $v))
            ->whereDate('sale_date', '>=', $dateFrom)
            ->whereDate('sale_date', '<=', $dateTo)
            ->latest('sale_date')
            ->latest('id')
            ->paginate(100);

        $names = $this->methodNames();

        return response()->json($sales->through(fn ($s) => array_merge(
            $s->only(self::FIELDS),
            [
                'payment_method_name' => $names[$s->payment_method] ?? $s->payment_method,
                'location_name' => $s->location?->name ?? '—',
                'client_name' => $s->client?->name,
            ],
        )));
    }

    public function analysis(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Sale::class);

        $request->validate([
            'location_id' => ['nullable', 'integer', 'exists:locations,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $dateFrom = $request->query('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->query('date_to', now()->toDateString());
        $locationId = $request->query('location_id');

        $rows = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->join('products as p', 'p.id', '=', 'si.product_id')
            ->where('s.is_reverted', false)
            ->whereDate('s.sale_date', '>=', $dateFrom)
            ->whereDate('s.sale_date', '<=', $dateTo)
            ->when($locationId, fn ($q, $v) => $q->where('s.location_id', $v))
            ->when($request->query('search'), fn ($q, $v) => $q->where('p.name', 'ilike', "%{$v}%"))
            ->groupBy('p.id', 'p.name', 'p.measure')
            ->orderBy('p.name')
            ->select('p.id as product_id', 'p.name as product_name', 'p.measure', DB::raw('SUM(si.quantity) as quantity_sold'))
            ->paginate(50);

        $shopLabel = $locationId ? Location::find($locationId)?->name : null;

        return response()->json([
            'data' => collect($rows->items())->map(fn ($row) => [
                'product_id' => $row->product_id,
                'product_name' => $row->product_name,
                'measure' => $row->measure,
                'quantity_sold' => $row->quantity_sold,
                'shop' => $shopLabel ?? 'All Shops',
            ]),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'last_page' => $rows->lastPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
            ],
        ]);
    }

    public function show(Sale $sale): JsonResponse
    {
        $this->authorize('viewAny', Sale::class);

        $sale->load(['items.product', 'serviceLines.service']);

        return response()->json(['data' => array_merge(
            $sale->only(self::FIELDS),
            ['payment_method_name' => $this->methodNames()[$sale->payment_method] ?? $sale->payment_method],
            ['items' => $sale->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product?->name ?? '—',
                'measure' => $item->product?->measure ?? 'piece',
                'batch_id' => $item->batch_id,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'price_tier' => $item->price_tier,
            ])],
            // Stationery service lines (no cost: sellers see sales, not costs).
            ['services' => $sale->serviceLines->map(fn (SaleService $line) => [
                'id' => $line->id,
                'service_id' => $line->service_id,
                'service_name' => $line->service?->name ?? '—',
                'charge_unit' => $line->service?->charge_unit,
                'quantity' => $line->quantity,
                'duplex' => $line->duplex,
                'unit_price' => $line->unit_price,
            ])],
        )]);
    }

    /**
     * A discount needs sales.discount; a unit_price other than the price the POS would apply to
     * that line (the same tier logic as store(): wholesale when the module is on and quantity
     * reaches the threshold, else retail) needs sales.price_override. Returns the first missing key.
     */
    private function missingPricingPermission(User $user, array $validated, bool $wholesale): ?string
    {
        if ((float) ($validated['discount_amount'] ?? 0) > 0 && ! $user->hasPermission('sales.discount')) {
            return 'sales.discount';
        }

        if ($user->hasPermission('sales.price_override')) {
            return null;
        }

        foreach ($validated['items'] ?? [] as $item) {
            if (! isset($item['unit_price'])) {
                continue;
            }
            $product = Product::find($item['product_id']);
            if ($product === null) {
                continue; // store() answers the missing product
            }
            // A pack line's default is the pack price (its unit_price is per pack).
            $defaultPrice = ($item['unit'] ?? null) === 'pack' && $product->hasPack()
                ? $product->pack_price
                : ($wholesale ? $product->priceFor(Quantity::normalize($item['quantity'])) : $product->retail_price);
            if (bccomp((string) $item['unit_price'], (string) $defaultPrice, 2) !== 0) {
                return 'sales.price_override';
            }
        }

        return null;
    }

    public function store(StoreSaleRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        // Without the wholesale_tier module the POS always sells at the retail price.
        $wholesale = Entitlements::forUser($user)?->hasModule('wholesale_tier') ?? true;

        if (($missing = $this->missingPricingPermission($user, $validated, $wholesale)) !== null) {
            return Permissions::deniedResponse($missing);
        }
        $sale = DB::transaction(function () use ($validated, $user, $wholesale) {
            // Products sold, and the materials the services sold will use.
            $serviceIds = array_column($validated['services'] ?? [], 'service_id');
            StockLock::shared([
                ...array_column($validated['items'] ?? [], 'product_id'),
                ...($serviceIds === [] ? [] : ServiceMaterial::whereIn('service_id', $serviceIds)->pluck('product_id')->all()),
            ]);

            // Admin can target any location; sellers are bound to their own location.
            $locationId = ($user->role === 'admin' && ! empty($validated['location_id']))
                ? $validated['location_id']
                : $user->location_id;

            $totalAmount = '0';
            $itemsToInsert = [];
            // Stationery costs a sale at the weighted average; retail keeps the latest purchase cost.
            $stationery = Permissions::businessType((int) $user->business_id) === 'stationery';

            foreach ($validated['items'] ?? [] as $item) {
                $product = Product::findOrFail($item['product_id']);
                $quantity = Quantity::normalize($item['quantity']);
                $unitCost = $stationery ? $product->stationeryCost() : $product->latest_cost;
                $costFloor = (float) ($unitCost ?? 0);
                if (($item['unit'] ?? null) === 'pack') {
                    if (! $product->hasPack()) {
                        throw ValidationException::withMessages(['items' => "{$product->name} has no pack: sell it in single units."]);
                    }
                    // N packs = N × size base units, at the pack price (or the price sent, per pack) per base unit.
                    $quantity = Quantity::normalize(bcmul($quantity, (string) $product->pack_size, 3));
                    $priceTier = 'retail';
                    $defaultPrice = $product->packUnitPrice();
                    if (isset($item['unit_price']) && $item['unit_price'] !== null) {
                        $item['unit_price'] = bcdiv((string) $item['unit_price'], (string) $product->pack_size, 2);
                    }
                } else {
                    $priceTier = $wholesale ? $product->priceTierFor($quantity) : 'retail';
                    $defaultPrice = $wholesale ? $product->priceFor($quantity) : $product->retail_price;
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
                foreach ($validated['services'] as $i => $line) {
                    $serviceLines[] = $this->priceServiceLine($line, $i, $off);
                    $totalAmount = bcadd($totalAmount, end($serviceLines)['line_total'], 2);
                }
            }

            $discount = $validated['discount_amount'] ?? 0;

            $sale = Sale::create([
                'location_id' => $locationId,
                'sold_by' => $user->id,
                'client_id' => $validated['client_id'] ?? null,
                'payment_method' => $validated['payment_method'],
                'total_amount' => bcsub($totalAmount, (string) $discount, 2),
                'discount_amount' => $discount,
                'sale_date' => $validated['sale_date'],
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

        return response()->json(['data' => $sale->only(self::FIELDS) + [
            'payment_method_name' => $this->methodNames()[$sale->payment_method] ?? $sale->payment_method,
        ]], 201);
    }

    /**
     * A service line priced at the service's fixed price, with the materials its recipe uses and
     * their cost at the weighted average.
     *
     * @param  list<string>  $off  activities switched off
     * @return array{row: array<string, mixed>, line_total: string, materials: list<array{product_id: int, quantity: string, unit_cost: string}>}
     */
    private function priceServiceLine(array $line, int $i, array $off): array
    {
        $service = Service::with('materials.product')->findOrFail($line['service_id']);
        if (! $service->is_active || in_array($service->activity, $off, true)) {
            throw ValidationException::withMessages(["services.{$i}.service_id" => "{$service->name} is not on sale."]);
        }
        $units = (string) (int) $line['quantity'];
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
                'unit_price' => $service->price,
                'material_cost' => bcadd($materialCost, '0.005', 2),
            ],
            'line_total' => Money::lineTotal((string) $service->price, $units),
            'materials' => $materials,
        ];
    }

    /** @return array<string, string> code => the method's CURRENT name (a renamed method shows its new name on old sales) */
    private function methodNames(): array
    {
        return PaymentMethod::query()->pluck('name', 'code')->all();
    }
}
