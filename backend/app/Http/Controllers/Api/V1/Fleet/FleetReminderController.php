<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\FleetReminder;
use App\Models\Vehicle;
use App\Services\Fleet\VehicleStatusService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Expiry reminders (V5): read with fleet.view, managed with fleet.manage. The Due soon list joins open
 * reminders inside their reminder window with active drivers whose licence expires within 30 days.
 */
class FleetReminderController extends Controller
{
    public const LICENCE_WINDOW_DAYS = 30;

    private static function today(): string
    {
        return Carbon::now(VehicleStatusService::TIMEZONE)->toDateString();
    }

    private static function daysLeft(string $due, string $today): int
    {
        return (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($due), false);
    }

    public static function row(FleetReminder $r, ?string $today = null): array
    {
        $today ??= self::today();

        return [
            'id' => $r->id,
            'vehicle' => $r->vehicle ? ['id' => $r->vehicle->id, 'plate_number' => $r->vehicle->plate_number] : null,
            'kind' => $r->kind,
            'title' => $r->displayTitle(),
            'custom_title' => $r->title,
            'due_on' => $r->due_on->toDateString(),
            'days_left' => self::daysLeft($r->due_on->toDateString(), $today),
            'remind_days_before' => $r->remind_days_before,
            'notes' => $r->notes,
            'done_at' => $r->done_at?->toIso8601String(),
            'done_by' => $r->doneBy ? ['id' => $r->doneBy->id, 'name' => $r->doneBy->name] : null,
            'done_note' => $r->done_note,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['vehicle_id' => ['nullable', 'integer'], 'state' => ['nullable', Rule::in(['open', 'done', 'all'])]]);
        $state = $f['state'] ?? 'open';
        $today = self::today();

        $rows = FleetReminder::with(['vehicle:id,plate_number', 'doneBy:id,name'])
            ->when($f['vehicle_id'] ?? null, fn ($q, $v) => $q->where('vehicle_id', (int) $v))
            ->when($state === 'open', fn ($q) => $q->whereNull('done_at'))
            ->when($state === 'done', fn ($q) => $q->whereNotNull('done_at'))
            ->orderBy('due_on')->orderBy('id')->limit(500)->get();

        return response()->json(['data' => $rows->map(fn ($r) => self::row($r, $today))->all()]);
    }

    /** Open reminders inside their window plus licences expiring soon, soonest first. */
    public static function due(): array
    {
        $today = self::today();
        $reminders = FleetReminder::with('vehicle:id,plate_number')->open()
            ->whereRaw('due_on - remind_days_before <= ?::date', [$today])
            ->get()
            ->map(fn (FleetReminder $r) => [
                'source' => 'reminder', 'id' => $r->id, 'title' => $r->displayTitle(), 'kind' => $r->kind,
                'vehicle' => $r->vehicle ? ['id' => $r->vehicle->id, 'plate_number' => $r->vehicle->plate_number] : null,
                'driver' => null,
                'due_on' => $r->due_on->toDateString(), 'days_left' => self::daysLeft($r->due_on->toDateString(), $today),
            ]);

        $until = CarbonImmutable::parse($today)->addDays(self::LICENCE_WINDOW_DAYS)->toDateString();
        $licences = Driver::where('status', 'active')->whereNotNull('licence_expiry')
            ->where('licence_expiry', '<=', $until)->get(['id', 'full_name', 'licence_expiry'])
            ->map(fn (Driver $d) => [
                'source' => 'licence', 'id' => $d->id, 'title' => 'Driving licence', 'kind' => 'licence',
                'vehicle' => null, 'driver' => ['id' => $d->id, 'full_name' => $d->full_name],
                'due_on' => $d->licence_expiry->toDateString(), 'days_left' => self::daysLeft($d->licence_expiry->toDateString(), $today),
            ]);

        return $reminders->concat($licences)->sortBy([['due_on', 'asc'], ['title', 'asc']])->values()->all();
    }

    public function dueList(): JsonResponse
    {
        return response()->json(['data' => self::due()]);
    }

    private static function rules(bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return [
            'vehicle_id' => [$create ? 'required' : 'prohibited', 'integer'],
            'kind' => [$req, Rule::in(FleetReminder::KINDS)],
            'title' => ['nullable', 'string', 'max:100'],
            'due_on' => [$req, 'date_format:Y-m-d'],
            'remind_days_before' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $v = $request->validate(self::rules(true));
        if (! Vehicle::whereKey($v['vehicle_id'])->exists()) {
            throw ValidationException::withMessages(['vehicle_id' => 'The selected vehicle is invalid.']);
        }
        $r = FleetReminder::create($v + ['created_by' => $request->user()->id]);

        return response()->json(['data' => self::row($r->load(['vehicle:id,plate_number', 'doneBy:id,name']))], 201);
    }

    private function openOrFail(int $id): FleetReminder
    {
        $r = FleetReminder::findOrFail($id);
        if ($r->done_at !== null) {
            throw ValidationException::withMessages(['reminder' => 'This reminder is already done.']);
        }

        return $r;
    }

    public function update(Request $request, int $reminder): JsonResponse
    {
        $v = $request->validate(self::rules(false));
        $r = $this->openOrFail($reminder);
        $r->update($v);

        return response()->json(['data' => self::row($r->fresh()->load(['vehicle:id,plate_number', 'doneBy:id,name']))]);
    }

    public function done(Request $request, int $reminder): JsonResponse
    {
        $v = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'next_due_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        [$done, $next] = DB::transaction(function () use ($reminder, $v, $request) {
            $r = FleetReminder::whereKey($reminder)->lockForUpdate()->firstOrFail();
            if ($r->done_at !== null) {
                throw ValidationException::withMessages(['reminder' => 'This reminder is already done.']);
            }
            if (($v['next_due_on'] ?? null) !== null && $v['next_due_on'] <= $r->due_on->toDateString()) {
                throw ValidationException::withMessages(['next_due_on' => 'The next due date must be after '.$r->due_on->toDateString().'.']);
            }
            $r->update(['done_at' => now(), 'done_by' => $request->user()->id, 'done_note' => $v['note'] ?? null]);
            $next = ($v['next_due_on'] ?? null) === null ? null : FleetReminder::create([
                'vehicle_id' => $r->vehicle_id, 'kind' => $r->kind, 'title' => $r->title, 'due_on' => $v['next_due_on'],
                'remind_days_before' => $r->remind_days_before, 'notes' => $r->notes, 'created_by' => $request->user()->id,
            ]);

            return [$r, $next];
        });

        $rel = ['vehicle:id,plate_number', 'doneBy:id,name'];

        return response()->json(['data' => self::row($done->load($rel)), 'next' => $next ? self::row($next->load($rel)) : null]);
    }

    public function destroy(int $reminder): JsonResponse
    {
        $this->openOrFail($reminder)->delete();

        return response()->json(null, 204);
    }
}
