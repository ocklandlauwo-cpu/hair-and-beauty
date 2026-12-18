<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\Expense;
use App\Support\BusinessContext;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Stationery equipment register (Phase 2, P2-1): assets with straight-line depreciation and an
 * append-only maintenance log. A maintenance cost is also recorded as an expense (category
 * maintenance) so it is counted once. Everything here needs equipment.manage.
 */
class AssetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $assets = Asset::with('location:id,name')
            ->addSelect(['next_due_on' => self::latestNextDue()])
            ->when($request->query('location_id'), fn ($q, $id) => $q->where('location_id', $id))
            ->orderByRaw("status = 'retired'")->orderBy('code')
            ->get();

        return response()->json(['data' => $assets->map(fn (Asset $a) => $this->present($a))]);
    }

    public function show(Request $request, Asset $asset): JsonResponse
    {
        $this->authorizeManage($request);
        $asset->load(['location:id,name', 'maintenance' => fn ($q) => $q->orderByDesc('maintenance_date')->orderByDesc('id'), 'maintenance.recorder:id,name']);
        // The most recent entry decides the next due date.
        $asset->next_due_on = $asset->maintenance->first()?->next_due_on?->toDateString();

        return response()->json(['data' => $this->present($asset) + [
            'maintenance' => $asset->maintenance->map(fn (AssetMaintenance $m) => [
                'id' => $m->id,
                'maintenance_date' => $m->maintenance_date->toDateString(),
                'kind' => $m->kind,
                'kind_label' => AssetMaintenance::KINDS[$m->kind] ?? $m->kind,
                'description' => $m->description,
                'cost' => $m->cost,
                'next_due_on' => $m->next_due_on?->toDateString(),
                'expense_id' => $m->expense_id,
                'recorded_by_name' => $m->recorder?->name,
            ])->values(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $asset = Asset::create($this->validated($request));

        return response()->json(['data' => $this->present($asset->load('location:id,name'))], 201);
    }

    public function update(Request $request, Asset $asset): JsonResponse
    {
        $this->authorizeManage($request);
        $asset->update($this->validated($request, $asset));

        return response()->json(['data' => $this->present($asset->fresh()->load('location:id,name'))]);
    }

    /** A maintenance entry; its cost (if any) is also an expense at the asset's location. */
    public function storeMaintenance(Request $request, Asset $asset): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'maintenance_date' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$asset->purchase_date->toDateString()],
            'kind' => ['required', Rule::in(array_keys(AssetMaintenance::KINDS))],
            'description' => ['required', 'string', 'max:255'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'next_due_on' => ['nullable', 'date', 'after:maintenance_date'],
        ]);
        $user = $request->user();
        // A cost also records an expense, so it needs the expense permission too.
        if ((float) ($data['cost'] ?? 0) > 0 && ! $user->hasPermission('expenses.record')) {
            return Permissions::deniedResponse('expenses.record');
        }

        $entry = DB::transaction(function () use ($asset, $data, $user) {
            $cost = (float) ($data['cost'] ?? 0);
            $expense = $cost > 0 ? Expense::create([
                'location_id' => $asset->location_id,
                'category' => 'maintenance',
                'amount' => $cost,
                'expense_date' => $data['maintenance_date'],
                'recorded_by' => $user->id,
                'notes' => mb_substr("{$asset->code} {$asset->name}: {$data['description']}", 0, 1000),
                'business_line' => 'shop',
            ]) : null;

            return $asset->maintenance()->create([
                'maintenance_date' => $data['maintenance_date'],
                'kind' => $data['kind'],
                'description' => $data['description'],
                'cost' => $cost,
                'next_due_on' => $data['next_due_on'] ?? null,
                'expense_id' => $expense?->id,
                'recorded_by' => $user->id,
            ]);
        });

        return response()->json(['data' => [
            'id' => $entry->id, 'expense_id' => $entry->expense_id, 'cost' => $entry->cost,
            'next_due_on' => $entry->next_due_on?->toDateString(),
        ]], 201);
    }

    /** Depreciation in a period per asset: book value at the start − book value at the end. */
    public function depreciation(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $from = Carbon::parse($data['from'] ?? now()->startOfMonth());
        $to = Carbon::parse($data['to'] ?? today());

        $rows = Asset::orderBy('code')->get()
            ->filter(fn (Asset $a) => $a->purchase_date->lte($to))
            ->map(function (Asset $a) use ($from, $to) {
                $start = $a->purchase_date->gt($from) ? (string) $a->cost : $a->bookValue($from);
                $end = $a->bookValue($to);

                return [
                    'asset_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'status' => $a->status,
                    'cost' => $a->cost, 'book_value_start' => $start, 'book_value_end' => $end,
                    'depreciation' => bcsub($start, $end, 2),
                ];
            })->values();

        return response()->json(['data' => [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'rows' => $rows,
            'total_depreciation' => number_format((float) $rows->sum(fn ($r) => (float) $r['depreciation']), 2, '.', ''),
        ]]);
    }

    /** Subquery: the next due date set by an asset's most recent maintenance entry. */
    public static function latestNextDue(): Builder
    {
        return AssetMaintenance::select('next_due_on')
            ->whereColumn('asset_maintenance.asset_id', 'assets.id')
            ->orderByDesc('maintenance_date')->orderByDesc('id')
            ->limit(1);
    }

    private function authorizeManage(Request $request): void
    {
        if (! $request->user()->hasPermission('equipment.manage')) {
            abort(Permissions::deniedResponse('equipment.manage'));
        }
    }

    private function validated(Request $request, ?Asset $asset = null): array
    {
        $req = $asset ? 'sometimes' : 'required';
        $data = $request->validate([
            'location_id' => [$req, 'integer', Rule::exists('locations', 'id')],
            'code' => [$req, 'string', 'max:30', Rule::unique('assets', 'code')->where('business_id', BusinessContext::id())->ignore($asset?->id)],
            'name' => [$req, 'string', 'max:100'],
            'kind' => [$req, Rule::in(array_keys(Asset::KINDS))],
            'serial_number' => ['nullable', 'string', 'max:60'],
            'purchase_date' => [$req, 'date', 'before_or_equal:today'],
            'cost' => [$req, 'numeric', 'min:0', 'max:999999999999'],
            'residual_value' => ['sometimes', 'numeric', 'min:0', 'max:999999999999'],
            'useful_life_months' => [$req, 'integer', 'min:1', 'max:600'],
            'warranty_expires_on' => ['nullable', 'date'],
            'status' => ['sometimes', Rule::in(Asset::STATUSES)],
            'retired_on' => ['nullable', 'date', 'before_or_equal:today'],
            'has_bw_counter' => ['sometimes', 'boolean'],
            'has_colour_counter' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $cost = (float) ($data['cost'] ?? $asset?->cost ?? 0);
        if ((float) ($data['residual_value'] ?? $asset?->residual_value ?? 0) > $cost) {
            abort(response()->json(['message' => 'The residual value cannot be more than the cost.', 'errors' => ['residual_value' => ['The residual value cannot be more than the cost.']]], 422));
        }
        // Retiring sets the date (today unless given); leaving retired clears it.
        $status = $data['status'] ?? $asset?->status ?? 'in_use';
        $data['retired_on'] = $status === 'retired' ? ($data['retired_on'] ?? $asset?->retired_on?->toDateString() ?? today()->toDateString()) : null;

        return $data;
    }

    private function present(Asset $a): array
    {
        $nextDue = $a->next_due_on ? Carbon::parse($a->next_due_on) : null;

        return [
            'id' => $a->id,
            'location_id' => $a->location_id,
            'location_name' => $a->location?->name,
            'code' => $a->code,
            'name' => $a->name,
            'kind' => $a->kind,
            'kind_label' => Asset::KINDS[$a->kind] ?? $a->kind,
            'serial_number' => $a->serial_number,
            'purchase_date' => $a->purchase_date->toDateString(),
            'cost' => $a->cost,
            'residual_value' => $a->residual_value,
            'useful_life_months' => $a->useful_life_months,
            'warranty_expires_on' => $a->warranty_expires_on?->toDateString(),
            'status' => $a->status,
            'retired_on' => $a->retired_on?->toDateString(),
            'has_bw_counter' => $a->has_bw_counter,
            'has_colour_counter' => $a->has_colour_counter,
            'notes' => $a->notes,
            'book_value' => $a->bookValue(),
            'next_due_on' => $nextDue?->toDateString(),
            'maintenance_due' => $a->status !== 'retired' && $nextDue !== null && $nextDue->lte(today()->addDays(7)),
        ];
    }
}
