<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SendCustomerSmsRequest;
use App\Models\Business;
use App\Models\Client;
use App\Models\SmsMessage;
use App\Services\Sms\SmsBalance;
use App\Services\Sms\SmsException;
use App\Services\Sms\SmsRecipient;
use App\Services\Sms\SmsSender;
use App\Support\BusinessContext;
use App\Support\Permissions;
use App\Support\Sms\SmsPhone;
use App\Support\Sms\SmsSegments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmsController extends Controller
{
    /** SMS left: retail administrators (dashboard.business) and vehicle rent viewers (rent.view, for payment SMS). */
    public function usage(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasPermission('dashboard.business') && ! $user->hasPermission('rent.view')) {
            return Permissions::deniedResponse('dashboard.business');
        }

        return response()->json(['data' => SmsBalance::for($this->business())->toArray()]);
    }

    public function messages(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('dashboard.business')) {
            return Permissions::deniedResponse('dashboard.business');
        }

        $page = SmsMessage::with(['client:id,name', 'user:id,name'])
            ->orderByDesc('id')
            ->paginate(50)
            ->through(fn (SmsMessage $m) => [
                'id' => $m->id,
                'kind' => $m->kind,
                'phone' => $m->phone,
                'label' => $m->kind === 'customer' ? ($m->client?->name ?? $m->phone) : ($m->user?->name ?? $m->phone),
                'segments' => $m->segments,
                'status' => $m->status,
                'error' => $m->error,
                'created_at' => $m->created_at?->toIso8601String(),
            ]);

        return response()->json($page);
    }

    public function sendToCustomers(SendCustomerSmsRequest $request, SmsSender $sender): JsonResponse
    {
        $ids = array_map('intval', $request->validated('client_ids'));
        $clients = Client::whereIn('id', $ids)->get()->keyBy('id');

        // One text per phone: later clients sharing a normalised phone are recorded as skipped.
        $recipients = [];
        $duplicates = [];
        $seen = [];
        $missing = 0;
        foreach ($ids as $id) {
            $client = $clients->get($id);
            if ($client === null) {
                // Deleted between validation and now: nothing to text, nothing charged.
                $missing++;

                continue;
            }
            $phone = SmsPhone::normalize($client->phone);
            if ($phone !== null && isset($seen[$phone])) {
                $duplicates[] = [$client->id, $phone];

                continue;
            }
            if ($phone !== null) {
                $seen[$phone] = true;
            }
            $recipients[] = new SmsRecipient($client->phone, clientId: $client->id, label: $client->name);
        }

        $text = $request->validated('message');
        $user = $request->user();

        try {
            // Not inside a DB transaction: the sender commits its charges before calling Beem.
            $outcome = $sender->send($this->business(), 'customer', $text, $recipients, $user);
        } catch (SmsException $e) {
            return response()->json(array_filter([
                'message' => $e->getMessage(),
                'code' => $e->isNotEnough() ? 'sms_not_enough' : 'sms_disabled',
                'needed' => $e->needed,
                'left' => $e->left,
            ], fn ($v) => $v !== null), 422);
        }

        $segments = SmsSegments::count($text);
        $duplicateIds = [];
        foreach ($duplicates as [$clientId, $phone]) {
            $duplicateIds[] = SmsMessage::create([
                'kind' => 'customer',
                'phone' => $phone,
                'client_id' => $clientId,
                'message' => $text,
                'segments' => $segments,
                'status' => 'skipped',
                'attempts' => 0,
                'error' => 'Duplicate phone',
                'sent_by' => $user->id,
            ])->id;
        }

        return response()->json(['data' => [
            'sent' => $outcome->sent,
            'failed' => $outcome->failed,
            'skipped' => $outcome->skipped + count($duplicateIds) + $missing,
            'segments_charged' => $outcome->segmentsCharged,
            'message_ids' => array_merge($outcome->messageIds, $duplicateIds),
        ]], 201);
    }

    private function business(): Business
    {
        return Business::findOrFail(BusinessContext::id());
    }
}
