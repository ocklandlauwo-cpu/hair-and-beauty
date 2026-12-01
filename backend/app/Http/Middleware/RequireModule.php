<?php

namespace App\Http\Middleware;

use App\Support\Subscription\Entitlements;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `module:{key}`: refuses the request with 403
 * module_disabled when the module is not ticked for the caller's business.
 * Users without a business (super admin) and guests pass through.
 */
class RequireModule
{
    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        $entitlements = Entitlements::forUser($request->user());

        if ($entitlements !== null) {
            foreach ($modules as $module) {
                if (! $entitlements->hasModule($module)) {
                    return Entitlements::moduleDisabledResponse($module);
                }
            }
        }

        return $next($request);
    }
}
