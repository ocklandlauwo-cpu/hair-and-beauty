<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `business-type:{type}`: refuses the request with 403 business_type_mismatch
 * when the caller's business is of another type (Business::TYPES). Users without a business
 * (super admin) and guests pass through.
 *
 * It runs before route model binding (middleware priority, bootstrap/app.php), so a wrong-type
 * caller gets this 403 rather than a 404 for a record their business can't see.
 */
class RequireBusinessType
{
    public const MESSAGE = "This feature isn't available for this type of business.";

    /** `business-type:retail,stationery` accepts any of the listed types. */
    public function handle(Request $request, Closure $next, string ...$types): Response
    {
        $user = $request->user();

        // Only the type column is read: building Entitlements here would cost every request extra
        // queries (this runs before business-access and its memoised status).
        if ($user !== null && $user->business_id !== null
            && ! in_array(Permissions::businessType((int) $user->business_id), $types, true)) {
            return self::mismatchResponse();
        }

        return $next($request);
    }

    public static function mismatchResponse(): JsonResponse
    {
        return response()->json(['code' => 'business_type_mismatch', 'message' => self::MESSAGE], 403);
    }
}
