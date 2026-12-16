<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Models\Driver;
use App\Models\DriverPortalToken;
use App\Support\BusinessContext;
use App\Support\Subscription\AccessStatus;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Driver portal session (Vehicle V7). Not Sanctum: a portal token is a random bearer string whose
 * sha256 is in driver_portal_tokens, so it can never authenticate a staff route (and a staff token
 * never matches here). Refuses expired tokens, a business that is off, inactive or not a vehicle
 * business, and drivers that are not active or have no PIN (all 401). The request then runs inside
 * the driver's business context; controllers read the driver from $request->attributes('portal_driver')
 * and must filter every query by that driver.
 */
class DriverPortalAuth
{
    public const UNAUTHENTICATED = 'Please sign in again.';

    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        if ($plain === null || $plain === '' || strlen($plain) > 200) {
            return self::denied();
        }

        $token = DriverPortalToken::where('token_hash', DriverPortalToken::hash($plain))->first();
        if ($token === null) {
            return self::denied();
        }
        if ($token->expires_at->isPast()) {
            $token->delete();

            return self::denied();
        }

        $business = Business::find($token->business_id);
        if ($business === null || ! $business->is_active || ($business->business_type ?? 'retail') !== 'vehicle'
            || AccessStatus::for($business)->status === AccessStatus::INACTIVE) {
            return self::denied();
        }

        return BusinessContext::run($business, function () use ($request, $next, $token, $business) {
            $driver = Driver::find($token->driver_id);
            if ($driver === null || ! $driver->portalEnabled()) {
                return self::denied();
            }
            if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
                $token->forceFill(['last_used_at' => now()])->save();
            }

            $request->attributes->set('portal_driver', $driver);
            $request->attributes->set('portal_business', $business);
            $request->attributes->set('portal_token', $token);

            return $next($request);
        });
    }

    private static function denied(): Response
    {
        return response()->json(['message' => self::UNAUTHENTICATED, 'code' => 'portal_unauthenticated'], 401);
    }
}
