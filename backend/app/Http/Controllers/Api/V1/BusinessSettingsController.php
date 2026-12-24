<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Role;
use App\Models\User;
use App\Services\BusinessLogo;
use App\Services\Sms\SalesSummary;
use App\Support\BusinessContext;
use App\Support\Permissions;
use App\Support\Sms\SmsPhone;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A business admin's settings (businesses.settings) and logo. Other settings keys are kept.
 *
 * PUT takes any of direct_purchase_roles, display_name, default_wholesale_threshold,
 * sms_summary_frequency (off|daily|weekly|monthly) and sms_summary_recipients (user ids); only the
 * keys sent change (at least one is required). Summary recipients must be active users of this
 * business on the built-in Administrator role with a valid phone, and a frequency other than off
 * needs at least one (the stored value counts for the key not sent). rent_payment_sms (boolean,
 * vehicle businesses only; missing means on) turns the driver's payment SMS on or off.
 */
class BusinessSettingsController extends Controller
{
    private const KEYS = [
        'direct_purchase_roles', 'display_name', 'default_wholesale_threshold',
        'sms_summary_frequency', 'sms_summary_recipients', 'rent_payment_sms',
        'contract_terms_sw', 'contract_terms_en', 'order_ready_sms', 'debt_reminder_sms',
    ];

    public const STATIONERY_ONLY = 'This setting is for stationery businesses.';

    /** Vehicle contracts: the terms each business writes itself (the system writes no legal text). */
    public const CONTRACT_TERMS_MAX = 10000;

    public const VEHICLE_ONLY = 'This setting is for vehicle businesses.';

    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return Permissions::deniedResponse('settings.manage');
        }

        if (! $request->hasAny(self::KEYS)) {
            throw ValidationException::withMessages([
                'settings' => ['Send at least one of: '.implode(', ', self::KEYS).'.'],
            ]);
        }

        $validated = $request->validate([
            'direct_purchase_roles' => ['sometimes', 'required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_array($value) && ! in_array('admin', $value, true)) {
                    $fail('The admin role must always be allowed to receive purchases into a shop.');
                }
            }],
            'direct_purchase_roles.*' => ['required', 'string', 'distinct', Rule::in(Entitlements::DIRECT_PURCHASE_ROLES)],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'default_wholesale_threshold' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
            'sms_summary_frequency' => ['sometimes', 'required', 'string', Rule::in(SalesSummary::FREQUENCIES)],
            'sms_summary_recipients' => ['sometimes', 'present', 'array', 'max:50'],
            'sms_summary_recipients.*' => ['integer', 'distinct'],
            'rent_payment_sms' => ['sometimes', 'required', 'boolean'],
            // Stationery customer orders (P3-1): the ready SMS and the automatic debt reminders.
            'order_ready_sms' => ['sometimes', 'required', 'boolean'],
            'debt_reminder_sms' => ['sometimes', 'required', 'boolean'],
            'contract_terms_sw' => ['sometimes', 'nullable', 'string', 'max:'.self::CONTRACT_TERMS_MAX],
            'contract_terms_en' => ['sometimes', 'nullable', 'string', 'max:'.self::CONTRACT_TERMS_MAX],
        ]);
        $vehicleOnly = array_values(array_intersect(['rent_payment_sms', 'contract_terms_sw', 'contract_terms_en'], array_keys($validated)));
        if ($vehicleOnly !== [] && Business::findOrFail(BusinessContext::id())->business_type !== 'vehicle') {
            throw ValidationException::withMessages(array_fill_keys($vehicleOnly, [self::VEHICLE_ONLY]));
        }
        $stationeryOnly = array_values(array_intersect(['order_ready_sms', 'debt_reminder_sms'], array_keys($validated)));
        if ($stationeryOnly !== [] && Business::findOrFail(BusinessContext::id())->business_type !== 'stationery') {
            throw ValidationException::withMessages(array_fill_keys($stationeryOnly, [self::STATIONERY_ONLY]));
        }
        $this->validateSummaryRecipients($validated);

        $changes = [];
        if (array_key_exists('direct_purchase_roles', $validated)) {
            $changes['direct_purchase_roles'] = array_values(array_intersect(Entitlements::DIRECT_PURCHASE_ROLES, $validated['direct_purchase_roles']));
        }
        if (array_key_exists('display_name', $validated)) {
            $name = trim((string) $validated['display_name']);
            $changes['display_name'] = $name === '' ? null : $name;
        }
        if (array_key_exists('default_wholesale_threshold', $validated)) {
            $changes['default_wholesale_threshold'] = (int) $validated['default_wholesale_threshold'];
        }
        if (array_key_exists('sms_summary_frequency', $validated)) {
            $changes['sms_summary_frequency'] = $validated['sms_summary_frequency'];
        }
        if (array_key_exists('rent_payment_sms', $validated)) {
            $changes['rent_payment_sms'] = (bool) $validated['rent_payment_sms'];
        }
        foreach (['order_ready_sms', 'debt_reminder_sms'] as $key) {
            if (array_key_exists($key, $validated)) {
                $changes[$key] = (bool) $validated[$key];
            }
        }
        foreach (['contract_terms_sw', 'contract_terms_en'] as $key) {
            if (array_key_exists($key, $validated)) {
                $text = trim(str_replace("\r\n", "\n", (string) $validated[$key]));
                $changes[$key] = $text === '' ? null : $text;
            }
        }
        if (array_key_exists('sms_summary_recipients', $validated)) {
            $changes['sms_summary_recipients'] = array_map('intval', array_values($validated['sms_summary_recipients']));
        }

        // Platform table without RLS: always the caller's own business. One statement, so a
        // concurrent write of another settings key is not lost.
        $businessId = BusinessContext::id();
        DB::update(
            'UPDATE businesses SET settings = settings || ?::jsonb, updated_at = now() WHERE id = ?',
            [json_encode((object) $changes), $businessId],
        );

        $business = Business::findOrFail($businessId);
        Entitlements::forget($business);

        return response()->json(['data' => [
            'settings' => $business->settings,
            'business' => self::branding($business),
            'entitlements' => Entitlements::for($business)->toArray(),
        ]]);
    }

    /**
     * Each recipient sent must be an active built-in Administrator of this business with a valid
     * phone; a frequency other than off (sent, or else stored) needs at least one recipient (sent,
     * or else stored).
     */
    private function validateSummaryRecipients(array $validated): void
    {
        if (! array_key_exists('sms_summary_frequency', $validated) && ! array_key_exists('sms_summary_recipients', $validated)) {
            return;
        }

        $stored = Business::findOrFail(BusinessContext::id())->settings ?? [];
        $frequency = $validated['sms_summary_frequency'] ?? ($stored['sms_summary_frequency'] ?? 'off');
        $ids = array_map('intval', $validated['sms_summary_recipients'] ?? ($stored['sms_summary_recipients'] ?? []));

        if (array_key_exists('sms_summary_recipients', $validated) && $ids !== []) {
            // Users are tenant rows: RLS and the business scope keep this to the caller's business.
            $adminRole = Role::where('base_role', 'admin')->where('is_builtin', true)->value('id');
            $allowed = $adminRole === null ? [] : User::whereIn('id', $ids)
                ->where('is_active', true)
                ->where('role_id', $adminRole)
                ->get(['id', 'phone'])
                ->filter(fn (User $u) => SmsPhone::normalize($u->phone) !== null)
                ->pluck('id')->all();

            if (array_diff($ids, $allowed) !== []) {
                throw ValidationException::withMessages([
                    'sms_summary_recipients' => ['Summary recipients must be active Administrators with a phone number.'],
                ]);
            }
        }

        if ($frequency !== 'off' && $ids === []) {
            throw ValidationException::withMessages([
                'sms_summary_recipients' => ['Choose at least one Administrator to receive the summary.'],
            ]);
        }
    }

    /** POST /business/logo (multipart, field `logo`). */
    public function storeLogo(Request $request, BusinessLogo $logos): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return Permissions::deniedResponse('settings.manage');
        }

        return self::uploadLogo($request, Business::findOrFail(BusinessContext::id()), $logos);
    }

    /** DELETE /business/logo. */
    public function destroyLogo(Request $request, BusinessLogo $logos): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return Permissions::deniedResponse('settings.manage');
        }

        $business = Business::findOrFail(BusinessContext::id());
        $logos->delete($business);

        return response()->json(['data' => self::branding($business)]);
    }

    /** Validates and stores the upload; shared with the Super Admin route. */
    public static function uploadLogo(Request $request, Business $business, BusinessLogo $logos): JsonResponse
    {
        $request->validate(BusinessLogo::rules());

        if ($logos->store($business, $request->file('logo')) === null) {
            return response()->json([
                'code' => 'invalid_logo',
                'message' => 'The logo must be a PNG, JPG, WebP or SVG image, and an SVG may not contain scripts, event handlers or external links.',
            ], 422);
        }

        return response()->json(['data' => self::branding($business)]);
    }

    /** @return array{name: string, display_name: ?string, logo_url: ?string, default_wholesale_threshold: int} */
    public static function branding(Business $business): array
    {
        return [
            'name' => $business->name,
            'display_name' => $business->settings['display_name'] ?? null,
            'logo_url' => $business->logoUrl(),
            'default_wholesale_threshold' => $business->defaultWholesaleThreshold(),
        ];
    }
}
