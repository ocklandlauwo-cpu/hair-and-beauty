<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Api\V1\DriverPortalController;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Driver;
use App\Models\DriverPortalToken;
use App\Support\BusinessContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Staff side of the driver portal (Vehicle V7, drivers.manage): set or reset a driver's 6-digit PIN
 * (shown once, stored as a bcrypt hash) or turn the portal off. Both end the driver's open sessions.
 */
class DriverPortalPinController extends Controller
{
    public static function portal(Driver $d): array
    {
        return [
            'enabled' => $d->portalEnabled(),
            'pin_set_at' => $d->portal_pin_set_at?->toIso8601String(),
            'last_login_at' => $d->portal_last_login_at?->toIso8601String(),
            'locked_until' => $d->portal_locked_until?->isFuture() ? $d->portal_locked_until->toIso8601String() : null,
        ];
    }

    public function store(int $driver): JsonResponse
    {
        $d = Driver::findOrFail($driver);
        if ($d->status !== 'active') {
            throw ValidationException::withMessages(['driver' => 'Only an active driver can use the portal.']);
        }

        $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        DB::transaction(function () use ($d, $pin) {
            $d->forceFill([
                'portal_pin_hash' => Hash::make($pin), 'portal_pin_set_at' => now(),
                'portal_failed_attempts' => 0, 'portal_locked_until' => null,
            ])->save();
            DriverPortalToken::where('driver_id', $d->id)->where('business_id', $d->business_id)->delete();
        });
        RateLimiter::clear(DriverPortalController::accountKey((int) $d->business_id, (int) $d->id));

        $slug = Business::whereKey(BusinessContext::id())->value('slug');

        return response()->json(['data' => [
            'pin' => $pin,
            'portal_path' => '/driver/'.$slug,
            'portal' => self::portal($d->fresh()),
        ]], 201);
    }

    public function destroy(int $driver): JsonResponse
    {
        $d = Driver::findOrFail($driver);
        DB::transaction(function () use ($d) {
            $d->forceFill(['portal_pin_hash' => null, 'portal_failed_attempts' => 0, 'portal_locked_until' => null])->save();
            DriverPortalToken::where('driver_id', $d->id)->where('business_id', $d->business_id)->delete();
        });

        return response()->json(['data' => ['portal' => self::portal($d->fresh())]]);
    }
}
