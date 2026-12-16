<?php

namespace App\Http\Controllers\Api\V1\Rent;

use App\Http\Controllers\Controller;
use App\Models\RentSuspension;
use App\Services\Rent\RentSuspensions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Rent suspensions (Vehicle V4): requested with rent.manage; approved, rejected and cancelled with suspensions.approve. */
class RentSuspensionController extends Controller
{
    public const RELATIONS = ['requestedBy:id,name', 'requestedByDriver:id,full_name', 'decidedBy:id,name', 'cancelledBy:id,name'];

    public static function row(RentSuspension $s): array
    {
        $user = fn ($u) => $u ? ['id' => $u->id, 'name' => $u->name] : null;

        return [
            'id' => $s->id,
            'rental_agreement_id' => $s->rental_agreement_id,
            'reason' => $s->reason,
            'starts_on' => $s->starts_on->toDateString(),
            'ends_on' => $s->ends_on->toDateString(),
            'days' => (int) $s->starts_on->diffInDays($s->ends_on) + 1,
            'notes' => $s->notes,
            'status' => $s->status,
            'requested_by' => $user($s->requestedBy),
            'requested_by_driver' => $s->requestedByDriver ? ['id' => $s->requestedByDriver->id, 'full_name' => $s->requestedByDriver->full_name] : null,
            'decided_by' => $user($s->decidedBy),
            'decided_at' => $s->decided_at?->toIso8601String(),
            'decision_note' => $s->decision_note,
            'cancelled_by' => $user($s->cancelledBy),
            'cancelled_at' => $s->cancelled_at?->toIso8601String(),
            'cancel_reason' => $s->cancel_reason,
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }

    public function store(Request $request, int $agreement): JsonResponse
    {
        $v = $request->validate([
            'reason' => ['required', Rule::in(RentSuspension::REASONS)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on', function ($attr, $value, $fail) use ($request) {
                $start = $request->input('starts_on');
                if (is_string($start) && strtotime($value) > strtotime($start.' +'.RentSuspension::MAX_DAYS.' days')) {
                    $fail('A suspension can be at most '.RentSuspension::MAX_DAYS.' days long.');
                }
            }],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $s = RentSuspensions::create($agreement, $v, $request->user());

        return response()->json(['data' => self::row($s->load(self::RELATIONS))], 201);
    }

    public function approve(Request $request, int $suspension): JsonResponse
    {
        return response()->json(['data' => self::row(RentSuspensions::approve($suspension, $request->user())->load(self::RELATIONS))]);
    }

    public function reject(Request $request, int $suspension): JsonResponse
    {
        $v = $request->validate(['note' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => self::row(RentSuspensions::reject($suspension, $request->user(), $v['note'])->load(self::RELATIONS))]);
    }

    public function cancel(Request $request, int $suspension): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return response()->json(['data' => self::row(RentSuspensions::cancel($suspension, $request->user(), $v['reason'])->load(self::RELATIONS))]);
    }
}
