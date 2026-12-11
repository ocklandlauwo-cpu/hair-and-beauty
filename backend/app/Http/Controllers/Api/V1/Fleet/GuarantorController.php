<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Fleet\GuarantorRequest;
use App\Models\Driver;
use App\Models\FleetDocument;
use App\Models\Guarantor;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class GuarantorController extends Controller
{
    private const FIELDS = ['full_name', 'phone', 'national_id', 'relationship', 'address', 'occupation', 'notes'];

    public static function present(Guarantor $g): array
    {
        return [
            'id' => $g->id,
            'driver_id' => $g->driver_id,
            'full_name' => $g->full_name,
            'phone' => $g->phone,
            'national_id' => $g->national_id,
            'relationship' => $g->relationship,
            'address' => $g->address,
            'occupation' => $g->occupation,
            'notes' => $g->notes,
        ];
    }

    public function store(GuarantorRequest $request, int $driver): JsonResponse
    {
        $driver = Driver::findOrFail($driver);
        $guarantor = $driver->guarantors()->create($request->safe()->only(self::FIELDS));

        return response()->json(['data' => self::present($guarantor)], 201);
    }

    public function update(GuarantorRequest $request, int $id): JsonResponse
    {
        $guarantor = Guarantor::findOrFail($id);
        $guarantor->update($request->safe()->only(self::FIELDS));

        return response()->json(['data' => self::present($guarantor->fresh())]);
    }

    public function destroy(int $id): JsonResponse
    {
        $guarantor = Guarantor::findOrFail($id);

        DB::transaction(function () use ($guarantor) {
            // Files arrive in Task 9; the rows go now.
            FleetDocument::where('owner_type', 'guarantor')->where('owner_id', $guarantor->id)->delete();
            $guarantor->delete();
        });

        return response()->json(null, 204);
    }
}
