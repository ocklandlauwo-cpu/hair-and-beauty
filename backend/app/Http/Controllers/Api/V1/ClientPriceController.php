<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\CustomerPrice;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A client's agreed prices (stationery P2-5): on services (services.manage) and on products per
 * single unit (products.set_prices). Read by anyone who sells to the client (sales.record or
 * orders.manage) so the sale screen shows the price that will be charged.
 */
class ClientPriceController extends Controller
{
    public function index(Request $request, Client $client): JsonResponse
    {
        $user = $request->user();
        // Clients belong to a shop: a seller reads only their own shop's clients.
        if ($user->role !== 'admin' && (int) $client->location_id !== (int) $user->location_id) {
            abort(404);
        }
        foreach (['sales.record', 'orders.manage', 'services.manage', 'products.set_prices'] as $key) {
            if ($user->hasPermission($key)) {
                return response()->json(['data' => CustomerPrice::with(['product:id,name,unit', 'service:id,name,charge_unit,price'])
                    ->where('client_id', $client->id)->orderBy('id')->get()->map(fn (CustomerPrice $p) => $this->present($p))->values()]);
            }
        }

        return Permissions::deniedResponse('sales.record');
    }

    /** Sets (adds or changes) the client's price on one product or service. */
    public function store(Request $request, Client $client): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['nullable', 'required_without:service_id', 'prohibits:service_id', 'integer', Rule::exists('products', 'id')],
            'service_id' => ['nullable', 'required_without:product_id', 'integer', Rule::exists('services', 'id')],
            'price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ]);
        $this->authorizeKind($request, ! empty($data['product_id']));
        $key = ! empty($data['product_id']) ? ['product_id' => $data['product_id']] : ['service_id' => $data['service_id']];

        $price = CustomerPrice::updateOrCreate(['client_id' => $client->id] + $key, ['price' => $data['price']]);

        return response()->json(['data' => $this->present($price->load(['product:id,name,unit', 'service:id,name,charge_unit,price']))], 201);
    }

    public function destroy(Request $request, Client $client, CustomerPrice $price): JsonResponse
    {
        if ((int) $price->client_id !== (int) $client->id) {
            abort(404);
        }
        $this->authorizeKind($request, $price->product_id !== null);
        $price->delete();

        return response()->json(null, 204);
    }

    private function authorizeKind(Request $request, bool $product): void
    {
        $key = $product ? 'products.set_prices' : 'services.manage';
        if (! $request->user()->hasPermission($key)) {
            abort(Permissions::deniedResponse($key));
        }
    }

    private function present(CustomerPrice $p): array
    {
        return [
            'id' => $p->id,
            'kind' => $p->product_id ? 'product' : 'service',
            'product_id' => $p->product_id,
            'service_id' => $p->service_id,
            'name' => $p->product?->name ?? $p->service?->name ?? '—',
            'unit' => $p->product ? $p->product->unit : $p->service?->charge_unit,
            'standard_price' => $p->service?->price,
            'price' => $p->price,
        ];
    }
}
