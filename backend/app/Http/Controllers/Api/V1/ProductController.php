<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreProductRequest;
use App\Http\Requests\Api\V1\UpdateProductRequest;
use App\Models\Business;
use App\Models\Product;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    private const FIELDS = ['id', 'category_id', 'name', 'sku', 'unit', 'measure', 'wholesale_threshold',
        'wholesale_price', 'retail_price', 'latest_cost', 'image_path', 'is_active',
        'pack_name', 'pack_size', 'pack_price', 'brand', 'specification', 'size', 'usage', 'avg_cost'];

    public function index(Request $request): JsonResponse
    {
        $query = Product::with('category')->orderBy('name');

        if ($search = $request->query('search')) {
            $query->where('name', 'ilike', "%{$search}%");
        }

        $perPage = min((int) ($request->query('per_page') ?? 50), 500);
        $products = $query->paginate($perPage);

        return response()->json([
            'data' => $products->getCollection()->map(fn (Product $p) => array_merge(
                $p->only(self::FIELDS),
                ['category_name' => $p->category?->name]
            )),
            'meta' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
            ],
        ]);
    }

    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = DB::transaction(function () use ($request) {
            Entitlements::forUser($request->user())->lockAndAssertCanAdd('products');

            $data = $request->validated();
            // Not sent (or null): the business's default threshold (settings, else 12).
            if (! isset($data['wholesale_threshold'])) {
                $data['wholesale_threshold'] = Business::find(BusinessContext::id())?->defaultWholesaleThreshold()
                    ?? Business::DEFAULT_WHOLESALE_THRESHOLD;
            }

            return Product::create($data);
        });

        return response()->json(['data' => $product->fresh()->only(self::FIELDS)], 201);
    }

    public function show(Product $product): JsonResponse
    {
        return response()->json(['data' => array_merge(
            $product->only(self::FIELDS),
            [
                'category_name' => $product->category?->name,
                'has_stock_history' => DB::table('stock_movements')->where('product_id', $product->id)->exists(),
                'has_fractional_history' => $product->hasFractionalHistory(),
            ]
        )]);
    }

    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $data = $request->validated();

        if (($data['measure'] ?? $product->measure) === 'piece' && $product->measure !== 'piece' && $product->hasFractionalHistory()) {
            return response()->json([
                'message' => 'This product has quantities with decimals, so it cannot go back to pieces.',
                'code' => 'measure_locked',
            ], 422);
        }

        $product->update($data);

        return response()->json(['data' => $product->fresh()->only(self::FIELDS)]);
    }

    public function destroy(Product $product): JsonResponse
    {
        $this->authorize('delete', $product);

        try {
            $product->delete();
        } catch (QueryException $e) {
            // FK constraint — product has linked sales, purchases, or movements
            if (str_contains($e->getMessage(), '23503')) {
                return response()->json([
                    'message' => 'Cannot delete this product because it has existing sales or purchase records.',
                ], 422);
            }
            throw $e;
        }

        return response()->json(['message' => 'Product deleted']);
    }
}
