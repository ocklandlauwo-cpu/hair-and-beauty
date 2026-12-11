<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\VehicleTypeRequest;
use App\Models\VehicleType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class VehicleTypeController extends Controller
{
    private function present(VehicleType $t): array
    {
        return ['id' => $t->id, 'name' => $t->name, 'is_active' => $t->is_active, 'vehicles_count' => $t->vehicles()->count()];
    }

    public function index(): JsonResponse
    {
        $types = VehicleType::orderByRaw('lower(name)')->get();

        return response()->json(['data' => $types->map(fn (VehicleType $t) => $this->present($t))->all()]);
    }

    public function store(VehicleTypeRequest $request): JsonResponse
    {
        try {
            $type = VehicleType::create(['name' => $request->validated('name'), 'is_active' => $request->validated('is_active') ?? true]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A vehicle type with this name already exists.']);
        }

        return response()->json(['data' => $this->present($type)], 201);
    }

    public function update(VehicleTypeRequest $request, int $id): JsonResponse
    {
        $type = VehicleType::findOrFail($id);
        try {
            $type->update(array_filter(
                ['name' => $request->validated('name'), 'is_active' => $request->validated('is_active')],
                fn ($v) => $v !== null,
            ));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A vehicle type with this name already exists.']);
        }

        return response()->json(['data' => $this->present($type->fresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        $type = VehicleType::findOrFail($id);
        if ($type->vehicles()->exists()) {
            return response()->json([
                'code' => 'vehicle_type_in_use',
                'message' => 'This vehicle type is used by vehicles, so it cannot be deleted. Deactivate it instead.',
            ], 422);
        }
        $type->delete();

        return response()->json(null, 204);
    }
}
