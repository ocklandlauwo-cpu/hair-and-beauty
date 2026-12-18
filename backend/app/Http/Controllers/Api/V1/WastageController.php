<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WastageEntry;
use App\Support\Permissions;
use App\Support\StockLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Stationery wastage (P2-3). Anyone with wastage.record records an entry for their shop (an admin
 * for any shop); it stays pending and touches no stock. wastage.approve approves it (the materials
 * leave stock once, at average cost), rejects it (never touches stock) or reverses an approval
 * (the stock comes back; both records stay). Costs are shown only to wastage.approve.
 */
class WastageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'wastage.record', 'wastage.approve');
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected', 'reversed'])],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $approver = $user->hasPermission('wastage.approve');

        $entries = WastageEntry::with(['lines.product:id,name,unit', 'location:id,name', 'asset:id,code', 'recorder:id,name', 'responsible:id,name', 'decider:id,name'])
            ->when(! $approver, fn ($q) => $q->where('location_id', $user->location_id))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('entry_date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('entry_date', '<=', $d))
            ->orderByRaw("status = 'pending' DESC")->orderByDesc('entry_date')->orderByDesc('id')
            ->limit(200)->get();

        return response()->json(['data' => $entries->map(fn (WastageEntry $e) => $this->present($e, $approver))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'wastage.record');
        $data = $request->validate([
            'location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')],
            'entry_date' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['required', Rule::in(array_keys(WastageEntry::REASONS))],
            'note' => ['nullable', 'string', 'max:255'],
            'responsible_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('business_id', $user->business_id)],
            'asset_id' => ['nullable', 'integer', Rule::exists('assets', 'id')],
            'counter' => ['nullable', 'required_with:asset_id', Rule::in(['bw', 'colour'])],
            'pages' => ['nullable', 'required_with:asset_id', 'integer', 'min:1', 'max:1000000'],
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
        ]);

        // Non-admins record for their own shop only.
        $locationId = $user->role === 'admin' ? ($data['location_id'] ?? null) : $user->location_id;
        if ($locationId === null) {
            throw ValidationException::withMessages(['location_id' => 'Choose the shop where the materials were wasted.']);
        }
        if ($data['reason'] === 'other' && trim((string) ($data['note'] ?? '')) === '') {
            throw ValidationException::withMessages(['note' => 'Describe what was wasted and why.']);
        }
        if (! empty($data['asset_id'])) {
            $asset = Asset::findOrFail($data['asset_id']);
            $has = $data['counter'] === 'colour' ? $asset->has_colour_counter : $asset->has_bw_counter;
            if ((int) $asset->location_id !== (int) $locationId || ! $has) {
                throw ValidationException::withMessages(['asset_id' => "{$asset->code} has no such counter at this shop."]);
            }
        }
        $measures = Product::whereIn('id', array_column($data['lines'], 'product_id'))->pluck('measure', 'id');
        foreach ($data['lines'] as $i => $line) {
            if (($measures[$line['product_id']] ?? 'piece') === 'piece' && floor((float) $line['quantity']) != (float) $line['quantity']) {
                throw ValidationException::withMessages(["lines.{$i}.quantity" => 'This product is counted in whole pieces.']);
            }
        }

        $entry = DB::transaction(function () use ($data, $user, $locationId) {
            $entry = WastageEntry::create([
                'location_id' => $locationId,
                'entry_date' => $data['entry_date'],
                'reason' => $data['reason'],
                'note' => trim((string) ($data['note'] ?? '')) ?: null,
                'responsible_user_id' => $data['responsible_user_id'] ?? null,
                'asset_id' => $data['asset_id'] ?? null,
                'counter' => empty($data['asset_id']) ? null : $data['counter'],
                'pages' => empty($data['asset_id']) ? 0 : (int) $data['pages'],
                'status' => 'pending',
                'recorded_by' => $user->id,
            ]);
            foreach ($data['lines'] as $line) {
                $entry->lines()->create(['product_id' => $line['product_id'], 'quantity' => $line['quantity']]);
            }

            return $entry;
        });

        return response()->json(['data' => $this->present($this->loaded($entry), $user->hasPermission('wastage.approve'))], 201);
    }

    /** Approve: the materials leave the shop's stock once, at their average cost now. */
    public function approve(Request $request, WastageEntry $entry): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'wastage.approve');
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;

        DB::transaction(function () use ($entry, $user, $note) {
            $entry = $this->lockPending($entry, 'approve');
            StockLock::shared($entry->lines->pluck('product_id'));
            $total = '0';
            foreach ($entry->lines as $line) {
                $unitCost = Product::findOrFail($line->product_id)->stationeryCost();
                $line->update(['unit_cost' => $unitCost]);
                $total = bcadd($total, bcmul((string) $line->quantity, $unitCost, 4), 4);
                StockMovement::create([
                    'product_id' => $line->product_id,
                    'location_id' => $entry->location_id,
                    'movement_type' => 'wastage',
                    'quantity' => bcmul((string) $line->quantity, '-1', 3),
                    'reference_type' => 'wastage',
                    'reference_id' => $entry->id,
                    'unit_cost' => $unitCost,
                    'performed_by' => $user->id,
                ]);
            }
            $entry->update([
                'status' => 'approved', 'total_cost' => bcadd($total, '0.005', 2),
                'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => $note ? trim($note) : null,
            ]);
        });

        return response()->json(['data' => $this->present($this->loaded($entry->fresh()), true)]);
    }

    /** Reject: kept with the note; stock is never touched. */
    public function reject(Request $request, WastageEntry $entry): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'wastage.approve');
        $note = $request->validate(['note' => ['required', 'string', 'max:255']])['note'];

        DB::transaction(function () use ($entry, $user, $note) {
            $this->lockPending($entry, 'reject')->update([
                'status' => 'rejected', 'decided_by' => $user->id, 'decided_at' => now(), 'decision_note' => trim($note),
            ]);
        });

        return response()->json(['data' => $this->present($this->loaded($entry->fresh()), true)]);
    }

    /** Reverse an approval made by mistake: the stock comes back; both records stay. */
    public function reverse(Request $request, WastageEntry $entry): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'wastage.approve');
        $note = $request->validate(['note' => ['required', 'string', 'max:255']])['note'];

        DB::transaction(function () use ($entry, $user, $note) {
            $entry = WastageEntry::with('lines')->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            if ($entry->status !== 'approved') {
                throw ValidationException::withMessages(['status' => 'Only approved wastage can be reversed.']);
            }
            StockLock::shared($entry->lines->pluck('product_id'));
            $taken = StockMovement::where('reference_type', 'wastage')->where('reference_id', $entry->id)->where('movement_type', 'wastage')->get();
            foreach ($taken as $m) {
                StockMovement::create([
                    'product_id' => $m->product_id,
                    'location_id' => $m->location_id,
                    'movement_type' => 'wastage_revert',
                    'quantity' => bcmul((string) $m->quantity, '-1', 3),
                    'reference_type' => 'wastage',
                    'reference_id' => $entry->id,
                    'unit_cost' => $m->unit_cost,
                    'performed_by' => $user->id,
                ]);
            }
            $entry->update(['status' => 'reversed', 'reversed_by' => $user->id, 'reversed_at' => now(), 'reverse_note' => trim($note)]);
        });

        return response()->json(['data' => $this->present($this->loaded($entry->fresh()), true)]);
    }

    /** Approved (not reversed) wastage in a period by reason, material, employee and machine. */
    public function report(Request $request): JsonResponse
    {
        $this->requireAny($request->user(), 'wastage.approve');
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'location_id' => ['nullable', 'integer'],
        ]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();

        $lines = DB::table('wastage_lines as wl')
            ->join('wastage_entries as we', 'we.id', '=', 'wl.wastage_entry_id')
            ->join('products as p', 'p.id', '=', 'wl.product_id')
            ->leftJoin('users as u', 'u.id', '=', 'we.responsible_user_id')
            ->leftJoin('assets as a', 'a.id', '=', 'we.asset_id')
            ->where('we.status', 'approved')
            ->whereBetween('we.entry_date', [$from, $to])
            ->when($data['location_id'] ?? null, fn ($q, $id) => $q->where('we.location_id', $id))
            ->get(['we.id as entry_id', 'we.reason', 'we.pages', 'p.id as product_id', 'p.name as product_name', 'p.unit',
                'u.name as employee', 'a.code as machine', 'wl.quantity', DB::raw('wl.quantity * wl.unit_cost AS cost')]);

        $fmt = fn ($v) => number_format((float) $v, 2, '.', '');
        $group = fn (string $key, callable $label) => $lines->groupBy($key)->map(fn ($g) => [
            'label' => $label($g->first()), 'entries' => $g->pluck('entry_id')->unique()->count(), 'cost' => $fmt($g->sum('cost')),
        ])->sortByDesc(fn ($r) => (float) $r['cost'])->values();

        return response()->json(['data' => [
            'period' => ['from' => $from, 'to' => $to],
            'by_reason' => $group('reason', fn ($r) => WastageEntry::REASONS[$r->reason] ?? $r->reason),
            'by_material' => $lines->groupBy('product_id')->map(fn ($g) => [
                'label' => $g->first()->product_name, 'unit' => $g->first()->unit,
                'quantity' => number_format((float) $g->sum('quantity'), 3, '.', ''), 'cost' => $fmt($g->sum('cost')),
            ])->sortByDesc(fn ($r) => (float) $r['cost'])->values(),
            'by_employee' => $group('employee', fn ($r) => $r->employee ?? 'Not named'),
            'by_machine' => $group('machine', fn ($r) => $r->machine ?? 'No machine'),
            'total_cost' => $fmt($lines->sum('cost')),
            'entries' => $lines->pluck('entry_id')->unique()->count(),
        ]]);
    }

    private function lockPending(WastageEntry $entry, string $action): WastageEntry
    {
        $entry = WastageEntry::with('lines')->whereKey($entry->id)->lockForUpdate()->firstOrFail();
        if ($entry->status !== 'pending') {
            throw ValidationException::withMessages(['status' => "Only pending wastage can be {$action}d: this entry is {$entry->status}."]);
        }

        return $entry;
    }

    private function loaded(WastageEntry $e): WastageEntry
    {
        return $e->load(['lines.product:id,name,unit', 'location:id,name', 'asset:id,code', 'recorder:id,name', 'responsible:id,name', 'decider:id,name']);
    }

    private function present(WastageEntry $e, bool $withCosts): array
    {
        return [
            'id' => $e->id,
            'location_id' => $e->location_id,
            'location_name' => $e->location?->name,
            'entry_date' => $e->entry_date->toDateString(),
            'reason' => $e->reason,
            'reason_label' => WastageEntry::REASONS[$e->reason] ?? $e->reason,
            'note' => $e->note,
            'responsible_name' => $e->responsible?->name,
            'asset_code' => $e->asset?->code,
            'counter' => $e->counter,
            'pages' => $e->pages,
            'status' => $e->status,
            'recorded_by_name' => $e->recorder?->name,
            'decided_by_name' => $e->decider?->name,
            'decided_at' => $e->decided_at?->toIso8601String(),
            'decision_note' => $e->decision_note,
            'reverse_note' => $e->reverse_note,
            'total_cost' => $withCosts ? $e->total_cost : null,
            'lines' => $e->lines->map(fn ($l) => [
                'product_id' => $l->product_id,
                'product_name' => $l->product?->name ?? '—',
                'unit' => $l->product?->unit,
                'quantity' => $l->quantity,
                'unit_cost' => $withCosts ? $l->unit_cost : null,
            ])->values(),
        ];
    }

    private function requireAny(User $user, string ...$anyOf): void
    {
        foreach ($anyOf as $key) {
            if ($user->hasPermission($key)) {
                return;
            }
        }
        abort(Permissions::deniedResponse($anyOf[0]));
    }
}
