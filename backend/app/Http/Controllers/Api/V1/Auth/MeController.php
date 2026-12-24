<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Platform\EndImpersonation;
use App\Services\Rent\RentPaymentSms;
use App\Services\Sms\OrderSms;
use App\Support\Permissions;
use App\Support\Subscription\AccessStatus;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $token = $user->currentAccessToken();
        $impersonation = EndImpersonation::isImpersonation($token)
            ? ['expires_at' => $token->expires_at?->toJSON()]
            : null;

        return response()->json(['data' => self::payload($user) + ['impersonation' => $impersonation]]);
    }

    public static function payload(User $user): array
    {
        $business = $user->business_id === null
            ? null
            : $user->business()->withoutGlobalScopes()->first();

        // `role` stays the base role string the app reads today; the business's own role is custom_role.
        $role = Permissions::roleOf($user);

        return $user->only([
            'id', 'name', 'email', 'phone', 'role', 'location_id', 'is_active',
        ]) + [
            'custom_role' => $role ? ['id' => $role->id, 'name' => $role->name, 'base_role' => $role->base_role] : null,
            'permissions' => Permissions::for($user),
        ] + ['business' => $business ? [
            'id' => $business->id,
            'name' => $business->name,
            'business_type' => $business->business_type ?? 'retail',
            // Project 4: the name and logo the app header shows (display_name falls back to name).
            'display_name' => $business->displayName(),
            'logo_url' => $business->logoUrl(),
            'default_wholesale_threshold' => $business->defaultWholesaleThreshold(),
            // Stored SMS summary settings, so the settings card can show what is saved.
            'sms_summary' => [
                'frequency' => $business->settings['sms_summary_frequency'] ?? 'off',
                'recipients' => array_values(array_filter((array) ($business->settings['sms_summary_recipients'] ?? []), 'is_int')),
            ],
            // Vehicle V3: whether drivers are texted when a rent payment is approved (missing = on).
            'rent_payment_sms' => RentPaymentSms::enabledFor($business),
            // Stationery customer orders (P3-1): the ready SMS and the automatic debt reminders (missing = on).
            'order_ready_sms' => OrderSms::enabled($business, OrderSms::READY_SETTING),
            'debt_reminder_sms' => OrderSms::enabled($business, OrderSms::DEBT_SETTING),
            // Vehicle contracts: the terms the business wrote for its contract PDF.
            'contract_terms' => ($business->business_type ?? 'retail') === 'vehicle' ? [
                'sw' => $business->settings['contract_terms_sw'] ?? null,
                'en' => $business->settings['contract_terms_en'] ?? null,
            ] : null,
            'access' => AccessStatus::for($business)->toArray(),
            'entitlements' => Entitlements::for($business)->toArray(),
        ] : null];
    }
}
