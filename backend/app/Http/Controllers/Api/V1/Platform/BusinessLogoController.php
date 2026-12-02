<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Api\V1\BusinessSettingsController;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\BusinessLogo;
use App\Support\BusinessContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Super Admin: a business's logo, same rules as the business's own Settings page. */
class BusinessLogoController extends Controller
{
    public function store(Request $request, Business $business, BusinessLogo $logos): JsonResponse
    {
        return BusinessContext::run($business, fn () => BusinessSettingsController::uploadLogo($request, $business, $logos));
    }

    public function destroy(Business $business, BusinessLogo $logos): JsonResponse
    {
        return BusinessContext::run($business, function () use ($business, $logos) {
            $logos->delete($business);

            return response()->json(['data' => BusinessSettingsController::branding($business)]);
        });
    }
}
