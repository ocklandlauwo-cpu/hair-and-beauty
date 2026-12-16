<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\Platform\ImpersonationController;
use App\Models\Business;
use App\Models\User;
use App\Support\Subscription\AccessStatus;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-request business access enforcement. Re-evaluated on every request, so a
 * business switched off (or expired) blocks tokens issued before the change.
 *
 * - inactive  → 403 business_inactive on every method
 * - read_only → 403 subscription_read_only on POST/PUT/PATCH/DELETE (allowlist aside)
 * - trial, active, grace → no restriction
 *
 * Users without a business (super admin) and guests pass through untouched.
 * The computed status is stored on the request as `business_access`.
 */
class EnsureBusinessAccess
{
    public const ATTRIBUTE = 'business_access';

    public const INACTIVE_MESSAGE = 'This business account is not active.';

    public const READ_ONLY_MESSAGE = 'Your subscription has expired. You can view and export data. Contact Biashara Kidigit to renew.';

    /** Route names that may write while the business is read-only. */
    public const READ_ONLY_ALLOWLIST = [
        'v1.auth.logout',
        'v1.auth.impersonation.end',
    ];

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(Request $request, Closure $next): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user === null || $user->business_id === null) {
            return $next($request);
        }

        $access = $request->attributes->get(self::ATTRIBUTE);

        if (! $access instanceof AccessStatus) {
            $business = Business::withoutGlobalScopes()->find($user->business_id);

            if ($business === null) {
                return $this->inactive($user);
            }

            $access = AccessStatus::for($business);
            $request->attributes->set(self::ATTRIBUTE, $access);
        }

        if ($access->status === AccessStatus::INACTIVE) {
            return $this->inactive($user);
        }

        if ($access->status === AccessStatus::READ_ONLY
            && in_array($request->method(), self::WRITE_METHODS, true)
            && ! in_array($request->route()?->getName(), self::READ_ONLY_ALLOWLIST, true)) {
            return $this->deny('subscription_read_only', self::READ_ONLY_MESSAGE);
        }

        return $next($request);
    }

    /**
     * A switched-off business: the sign-in token used is revoked on the server too (not only dropped
     * by the browser). A "log in as" token is left for the browser, which ends it through
     * /auth/impersonation/end so the log gets its real end time.
     */
    private function inactive(User $user): Response
    {
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken && $token->name !== ImpersonationController::TOKEN_NAME) {
            $token->delete();
        }

        return $this->deny('business_inactive', self::INACTIVE_MESSAGE);
    }

    private function deny(string $code, string $message): Response
    {
        return response()->json(['code' => $code, 'message' => $message], 403);
    }
}
