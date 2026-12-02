<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `permission:{key}`: refuses the request with 403 permission_denied when the
 * caller's role lacks the key. Users without a business (super admin) and guests pass through,
 * as with the plan gates; an impersonation acts as the business admin and is checked as such.
 */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        $user = $request->user();

        if ($user !== null && $user->business_id !== null) {
            foreach ($keys as $key) {
                if (! Permissions::has($user, $key)) {
                    return Permissions::deniedResponse($key);
                }
            }
        }

        return $next($request);
    }
}
