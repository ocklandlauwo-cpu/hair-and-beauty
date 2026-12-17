<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Api\V1\Fleet\FleetDocumentController;
use App\Http\Controllers\Controller;
use App\Models\FleetDocument;
use App\Models\RentalAgreement;
use App\Models\RentalContract;
use App\Services\Rent\RentContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Issued contract versions of a rental agreement: list, issue, PDF and owner approval. */
class RentalContractController extends Controller
{
    public function index(int $agreement): JsonResponse
    {
        $a = RentalAgreement::findOrFail($agreement);
        $versions = RentalContract::with(['issuedBy:id,name', 'approvedBy:id,name'])
            ->where('rental_agreement_id', $a->id)->orderByDesc('version')->get();
        $docs = FleetDocument::where('owner_type', 'contract')->whereIn('owner_id', $versions->pluck('id'))->orderBy('id')->get()->groupBy('owner_id');

        return response()->json(['data' => $versions->map(fn (RentalContract $c) => self::present($c, $docs->get($c->id, collect())))->values()]);
    }

    public function store(Request $request, int $agreement): JsonResponse
    {
        $c = RentContract::issue(RentalAgreement::findOrFail($agreement), $request->user());

        return response()->json(['data' => self::present($c->load(['issuedBy:id,name', 'approvedBy:id,name']), collect())], 201);
    }

    public function pdf(int $contract): Response
    {
        $c = RentalContract::findOrFail($contract);

        return response(RentContract::pdf(RentContract::view($c->snapshot, $c)), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="contract-'.$c->rental_agreement_id.'-v'.$c->version.'.pdf"',
        ]);
    }

    public function approve(Request $request, int $contract): JsonResponse
    {
        $c = RentContract::approve(RentalContract::findOrFail($contract), $request->user());
        $docs = FleetDocument::where('owner_type', 'contract')->where('owner_id', $c->id)->orderBy('id')->get();

        return response()->json(['data' => self::present($c->load(['issuedBy:id,name', 'approvedBy:id,name']), $docs)]);
    }

    private static function present(RentalContract $c, $docs): array
    {
        return [
            'id' => $c->id,
            'version' => $c->version,
            'status' => $c->status,
            'issued_at' => $c->issued_at?->toIso8601String(),
            'issued_by' => $c->issuedBy?->name,
            'approved_at' => $c->approved_at?->toIso8601String(),
            'approved_by' => $c->approvedBy?->name,
            'signed' => $docs->contains(fn (FleetDocument $d) => $d->kind === 'signed_contract'),
            'documents' => $docs->map(fn (FleetDocument $d) => FleetDocumentController::present($d))->values(),
        ];
    }
}
