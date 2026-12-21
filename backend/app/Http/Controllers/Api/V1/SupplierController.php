<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Suppliers: name, contact number, location. Anyone on the retail engine reads the list (the
 * purchase form's dropdown; ?active=1 for active ones only); adding, editing and deleting need
 * suppliers.manage. A supplier used on purchases cannot be deleted: deactivate it instead.
 */
class SupplierController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $suppliers = Supplier::withCount('purchases')
            ->when($request->boolean('active'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name')
            ->get();
        $manager = $request->user()->hasPermission('suppliers.manage');

        return response()->json(['data' => $suppliers->map(fn (Supplier $s) => $this->present($s, $manager))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        // Refresh so database defaults (is_active) come back in the response.
        $supplier = Supplier::create($this->validated($request))->refresh();

        return response()->json(['data' => $this->present($supplier->loadCount('purchases'), true)], 201);
    }

    public function update(Request $request, Supplier $supplier): JsonResponse
    {
        $this->authorizeManage($request);
        $supplier->update($this->validated($request, $supplier));

        return response()->json(['data' => $this->present($supplier->fresh()->loadCount('purchases'), true)]);
    }

    public function destroy(Request $request, Supplier $supplier): JsonResponse
    {
        $this->authorizeManage($request);
        $used = $supplier->purchases()->count();
        if ($used > 0) {
            return response()->json([
                'message' => "{$supplier->name} is on {$used} purchase(s), so it cannot be deleted. Deactivate it instead.",
            ], 422);
        }
        $supplier->delete();

        return response()->json(null, 204);
    }

    private function authorizeManage(Request $request): void
    {
        if (! $request->user()->hasPermission('suppliers.manage')) {
            abort(Permissions::deniedResponse('suppliers.manage'));
        }
    }

    private function validated(Request $request, ?Supplier $supplier = null): array
    {
        $req = $supplier ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+()\-\s]{6,30}$/'],
            'location' => ['nullable', 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
        ], ['contact_phone.regex' => 'Enter a valid contact number (digits, spaces, + and -).']);

        foreach (['name', 'contact_phone', 'location'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null) {
                $data[$field] = trim(preg_replace('/\s+/', ' ', $data[$field]));
                if ($data[$field] === '' && $field !== 'name') {
                    $data[$field] = null;
                }
            }
        }
        if (array_key_exists('name', $data)) {
            if ($data['name'] === '') {
                throw ValidationException::withMessages(['name' => 'Enter the supplier name.']);
            }
            $taken = Supplier::where(DB::raw('lower(name)'), mb_strtolower($data['name']))
                ->when($supplier, fn ($q) => $q->whereKeyNot($supplier->id))
                ->where('business_id', BusinessContext::id())->exists();
            if ($taken) {
                throw ValidationException::withMessages(['name' => 'A supplier with this name already exists.']);
            }
        }

        return $data;
    }

    private function present(Supplier $s, bool $manager): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'contact_phone' => $s->contact_phone,
            'location' => $s->location,
            'is_active' => $s->is_active,
        ] + ($manager ? ['purchases_count' => (int) ($s->purchases_count ?? 0)] : []);
    }
}
