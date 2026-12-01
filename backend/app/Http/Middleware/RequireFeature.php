<?php

namespace App\Http\Middleware;

use App\Support\Subscription\Entitlements;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `feature:{key}`: refuses the request with 403
 * plan_feature_locked when the caller's business plan lacks the feature.
 * Users without a business (super admin) and guests pass through.
 */
class RequireFeature
{
    public function handle(Request $request, Closure $next, string ...$features): Response
    {
        $entitlements = Entitlements::forUser($request->user());

        if ($entitlements !== null) {
            foreach ($features as $feature) {
                if (! $entitlements->hasFeature($feature)) {
                    return Entitlements::featureLockedResponse($feature, $entitlements->requiredPlanFor($feature));
                }
            }
        }

        return $next($request);
    }
}
