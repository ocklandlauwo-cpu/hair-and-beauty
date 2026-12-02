<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\Subscription\AccessStatus;
use Illuminate\Http\JsonResponse;

/**
 * GET /public/businesses/{slug} (no auth): the name and logo for a business's branded login page.
 * Only {name, logo_url} is ever returned. A business that is switched off or whose access status
 * is inactive answers exactly like an unknown slug (404); read-only and grace businesses still
 * show their login.
 */
class PublicBusinessController extends Controller
{
    public function __invoke(string $slug): JsonResponse
    {
        $business = self::activeBySlug($slug);

        if ($business === null) {
            return response()->json(['message' => 'Business not found.'], 404);
        }

        return response()->json(['data' => [
            'name' => $business->displayName(),
            'logo_url' => $business->logoUrl(),
        ]]);
    }

    /**
     * The business with this slug if its branded login is open, else null. businesses is a
     * platform table without RLS, so this works without a business context.
     */
    public static function activeBySlug(string $slug): ?Business
    {
        if ($slug === '' || strlen($slug) > 100) {
            return null;
        }

        // Only what the access status, name and logo need.
        $business = Business::query()
            ->select(['id', 'name', 'is_active', 'trial_ends_at', 'settings'])
            ->where('slug', $slug)
            ->first();

        if ($business === null || ! $business->is_active || AccessStatus::for($business)->status === AccessStatus::INACTIVE) {
            return null;
        }

        return $business;
    }
}
