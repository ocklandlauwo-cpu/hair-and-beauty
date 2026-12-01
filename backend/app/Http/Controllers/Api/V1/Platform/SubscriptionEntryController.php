<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Platform\StoreSubscriptionEntryRequest;
use App\Models\Business;
use App\Models\SubscriptionEntry;
use App\Services\Platform\RecordSubscriptionEntry;
use App\Support\Subscription\AccessStatus;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SubscriptionEntryController extends Controller
{
    public function store(StoreSubscriptionEntryRequest $request, Business $business, RecordSubscriptionEntry $record): JsonResponse
    {
        $entry = $record->handle($business, $request->validated(), $request->user());

        return response()->json(['data' => $this->payload($entry)], 201);
    }

    /** Entries are never edited or deleted: a mistake is voided with a reason and re-entered. */
    public function void(Request $request, SubscriptionEntry $entry): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        DB::transaction(function () use ($request, $entry, $data) {
            $business = Business::whereKey($entry->business_id)->lockForUpdate()->firstOrFail();

            // Conditional update, so two concurrent voids can't both succeed.
            $updated = SubscriptionEntry::whereKey($entry->id)->whereNull('voided_at')->update([
                'voided_at' => now(),
                'voided_by' => $request->user()->id,
                'void_reason' => $data['reason'],
            ]);
            if ($updated === 0) {
                throw ValidationException::withMessages(['entry' => 'This entry is already voided.']);
            }

            // The current plan follows the latest remaining subscription; with none left it stays as is.
            if ($entry->type === 'subscription') {
                $planId = SubscriptionEntry::where('business_id', $business->id)->notVoided()
                    ->where('type', 'subscription')
                    ->orderByDesc('period_end')->orderByDesc('id')
                    ->value('plan_id');
                if ($planId !== null && $planId !== $business->plan_id) {
                    $business->update(['plan_id' => $planId]);
                }
            }
            // A voided add-on or plan change alters the limits: drop any memoised entitlements.
            Entitlements::forget($business);
        });

        return response()->json(['data' => $this->payload($entry)]);
    }

    private function payload(SubscriptionEntry $entry): array
    {
        return [
            'entry' => $entry->refresh()->toPlatformArray(),
            'access' => AccessStatus::for(Business::findOrFail($entry->business_id))->toArray(),
        ];
    }
}
