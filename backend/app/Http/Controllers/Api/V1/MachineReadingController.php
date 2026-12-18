<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Business;
use App\Models\MachineReading;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\CounterReconciliation;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Daily machine counter readings (stationery P2-2). Recording needs counters.record (a seller only
 * for the machines of their shop); reviewing, the tolerance and the report need counters.review.
 * Figures come from CounterReconciliation.
 */
class MachineReadingController extends Controller
{
    /** The day's sheet: every machine with counters (in scope), each counter's reading and figures. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'counters.record', 'counters.review');
        $data = $request->validate(['date' => ['nullable', 'date', 'before_or_equal:today'], 'location_id' => ['nullable', 'integer']]);
        $date = $data['date'] ?? today()->toDateString();
        $tolerance = CounterReconciliation::tolerance($this->business());

        $machines = $this->machines($user, $data['location_id'] ?? null);
        $readings = MachineReading::with('recorder:id,name')->withCount('edits')->whereIn('asset_id', $machines->pluck('id'))
            ->whereDate('reading_date', $date)->get()->keyBy(fn ($r) => "{$r->asset_id}|{$r->counter}");

        return response()->json(['data' => [
            'date' => $date,
            'tolerance' => $tolerance,
            'can_review' => $user->hasPermission('counters.review'),
            'machines' => $machines->map(fn (Asset $a) => [
                'asset_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'location_name' => $a->location?->name,
                'counters' => collect(self::countersOf($a))->map(fn (string $counter) => [
                    'counter' => $counter,
                    'label' => MachineReading::COUNTERS[$counter],
                    'suggested_opening' => CounterReconciliation::lastClosing($a, $counter, $date),
                    'reading' => ($r = $readings->get("{$a->id}|{$counter}")) ? $this->present($r, $a, $tolerance) : null,
                ])->values(),
            ])->values(),
        ]]);
    }

    /** Record (or correct, until reviewed) one counter's reading for a day. */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'counters.record');
        $data = $request->validate([
            'asset_id' => ['required', 'integer', Rule::exists('assets', 'id')],
            'reading_date' => ['required', 'date', 'before_or_equal:today'],
            'counter' => ['required', Rule::in(array_keys(MachineReading::COUNTERS))],
            'opening' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'closing' => ['nullable', 'integer', 'gte:opening', 'max:999999999999'],
            'internal_use' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'meter_reset' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['closing.gte' => 'The closing reading cannot be below the opening.']);

        // The people whose pages are checked record today only; past days are corrected by a reviewer.
        if (! $user->hasPermission('counters.review') && $data['reading_date'] !== today()->toDateString()) {
            abort(response()->json(['message' => "Only today's readings can be recorded. Ask the owner to correct a past day."], 403));
        }
        $asset = Asset::with('location:id,name')->findOrFail($data['asset_id']);
        if ($user->role !== 'admin' && (int) $asset->location_id !== (int) $user->location_id) {
            abort(response()->json(['message' => 'You can record readings only for the machines of your shop.'], 403));
        }
        if ($asset->status === 'retired' || ! in_array($data['counter'], self::countersOf($asset), true)) {
            throw ValidationException::withMessages(['counter' => "{$asset->code} has no such counter in use."]);
        }
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $last = CounterReconciliation::lastClosing($asset, $data['counter'], $data['reading_date']);
        if ($last !== null && (int) $data['opening'] !== $last && $note === null) {
            throw ValidationException::withMessages(['note' => "The opening differs from the last closing ({$last}). Add a note saying why."]);
        }
        if ((int) ($data['internal_use'] ?? 0) > 0 && $note === null) {
            throw ValidationException::withMessages(['note' => 'Say what the internal-use pages were for.']);
        }
        if (($data['meter_reset'] ?? false) && $note === null) {
            throw ValidationException::withMessages(['note' => 'Say why the meter was reset or replaced.']);
        }

        $reading = DB::transaction(function () use ($asset, $data, $note, $user) {
            $reading = MachineReading::where('asset_id', $asset->id)->whereDate('reading_date', $data['reading_date'])
                ->where('counter', $data['counter'])->lockForUpdate()->first();
            if ($reading?->reviewed_at !== null) {
                throw ValidationException::withMessages(['reading_date' => 'This reading has been reviewed and is locked.']);
            }
            $values = [
                'opening' => $data['opening'], 'closing' => $data['closing'] ?? null, 'internal_use' => $data['internal_use'] ?? 0,
                'meter_reset' => (bool) ($data['meter_reset'] ?? false), 'note' => $note, 'recorded_by' => $user->id,
            ];
            if ($reading === null) {
                return MachineReading::create($values + ['asset_id' => $asset->id, 'reading_date' => $data['reading_date'], 'counter' => $data['counter']]);
            }
            // Every correction is kept: who changed what, from what, to what.
            $before = $reading->only(array_keys($values));
            $reading->fill($values);
            if ($reading->isDirty()) {
                $reading->edits()->create(['changed_by' => $user->id, 'before' => $before, 'after' => $reading->only(array_keys($values))]);
                $reading->save();
            }

            return $reading;
        });

        $tolerance = CounterReconciliation::tolerance($this->business());

        return response()->json(['data' => $this->present($reading->fresh()->load('recorder:id,name'), $asset, $tolerance)], 201);
    }

    /** The owner reviews a reading with a gap beyond the tolerance: its figures are frozen. */
    public function review(Request $request, MachineReading $reading): JsonResponse
    {
        $user = $request->user();
        $this->requireAny($user, 'counters.review');
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        $result = DB::transaction(function () use ($reading, $data, $user) {
            $reading = MachineReading::whereKey($reading->id)->lockForUpdate()->firstOrFail();
            $asset = Asset::findOrFail($reading->asset_id);
            $figures = CounterReconciliation::figures($reading, $asset, CounterReconciliation::tolerance($this->business()));
            if ($figures['status'] !== 'needs_review') {
                throw ValidationException::withMessages(['reading' => $figures['status'] === 'reviewed'
                    ? 'This reading has already been reviewed.'
                    : 'Only a closed reading with a gap beyond the tolerance needs review.']);
            }
            unset($figures['status']);
            $reading->update(['reviewed_by' => $user->id, 'reviewed_at' => now(), 'review_note' => trim($data['note']), 'reviewed_figures' => $figures]);

            return [$reading, $asset];
        });

        return response()->json(['data' => $this->present($result[0]->fresh()->load(['recorder:id,name', 'reviewer:id,name']), $result[1], 0)]);
    }

    /** A reading's corrections, newest first (reviewers). */
    public function edits(Request $request, MachineReading $reading): JsonResponse
    {
        $this->requireAny($request->user(), 'counters.review');

        return response()->json(['data' => $reading->edits()->with('changer:id,name')->orderByDesc('id')->get()->map(fn ($e) => [
            'changed_by_name' => $e->changer?->name,
            'changed_at' => $e->created_at?->toIso8601String(),
            'before' => $e->before,
            'after' => $e->after,
        ])->values()]);
    }

    public function updateTolerance(Request $request): JsonResponse
    {
        $this->requireAny($request->user(), 'counters.review');
        $data = $request->validate(['tolerance' => ['required', 'integer', 'min:0', 'max:100000']]);
        DB::update(
            'UPDATE businesses SET settings = settings || ?::jsonb, updated_at = now() WHERE id = ?',
            [json_encode([CounterReconciliation::TOLERANCE_SETTING => (int) $data['tolerance']]), BusinessContext::id()],
        );

        return response()->json(['data' => ['tolerance' => (int) $data['tolerance']]]);
    }

    /** Readings in a period with their figures, and totals (owner report). */
    public function report(Request $request): JsonResponse
    {
        $this->requireAny($request->user(), 'counters.review');
        $data = $request->validate([
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from'],
            'asset_id' => ['nullable', 'integer'],
        ]);
        $from = $data['from'] ?? now()->startOfMonth()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        $tolerance = CounterReconciliation::tolerance($this->business());

        $readings = MachineReading::with(['asset.location:id,name', 'recorder:id,name', 'reviewer:id,name'])->withCount('edits')
            ->whereBetween('reading_date', [$from, $to])
            ->when($data['asset_id'] ?? null, fn ($q, $id) => $q->where('asset_id', $id))
            ->orderBy('reading_date')->orderBy('asset_id')->orderBy('counter')
            ->get();
        $rows = $readings->map(fn (MachineReading $r) => ['code' => $r->asset->code, 'name' => $r->asset->name] + $this->present($r, $r->asset, $tolerance));
        $closed = $rows->filter(fn ($r) => $r['figures']['actual'] !== null);

        return response()->json(['data' => [
            'period' => ['from' => $from, 'to' => $to],
            'rows' => $rows->values(),
            'totals' => [
                'actual' => (int) $closed->sum(fn ($r) => $r['figures']['actual']),
                'accounted' => (int) $closed->sum(fn ($r) => $r['figures']['accounted']),
                'unaccounted' => (int) $closed->sum(fn ($r) => $r['figures']['unaccounted']),
                'value' => number_format((float) $closed->sum(fn ($r) => (float) ($r['figures']['value'] ?? 0)), 2, '.', ''),
                'needs_review' => $rows->where('figures.status', 'needs_review')->count(),
            ],
        ]]);
    }

    /** @return list<string> the counters an asset has */
    public static function countersOf(Asset $asset): array
    {
        return array_keys(array_filter(['bw' => $asset->has_bw_counter, 'colour' => $asset->has_colour_counter]));
    }

    private function machines(User $user, ?int $locationId)
    {
        return Asset::with('location:id,name')
            ->where('status', '!=', 'retired')
            ->where(fn ($q) => $q->where('has_bw_counter', true)->orWhere('has_colour_counter', true))
            ->when($user->role !== 'admin', fn ($q) => $q->where('location_id', $user->location_id))
            ->when($user->role === 'admin' && $locationId, fn ($q) => $q->where('location_id', $locationId))
            ->orderBy('code')
            ->get();
    }

    private function present(MachineReading $r, Asset $asset, int $tolerance): array
    {
        return [
            'id' => $r->id,
            'asset_id' => $r->asset_id,
            'reading_date' => $r->reading_date->toDateString(),
            'counter' => $r->counter,
            'opening' => $r->opening,
            'closing' => $r->closing,
            'internal_use' => $r->internal_use,
            'meter_reset' => $r->meter_reset,
            'note' => $r->note,
            'recorded_by_name' => $r->recorder?->name,
            'reviewed_by_name' => $r->reviewer?->name,
            'reviewed_at' => $r->reviewed_at?->toIso8601String(),
            'review_note' => $r->review_note,
            'edits' => (int) ($r->edits_count ?? $r->edits()->count()),
            'figures' => CounterReconciliation::figures($r, $asset, $tolerance),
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

    private function business(): Business
    {
        return Business::findOrFail(BusinessContext::id());
    }
}
