<?php

namespace App\Console\Concerns;

use App\Models\Business;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Console\Command;

trait RunsPerBusiness
{
    /**
     * Run $fn once per active business inside its context. A failure in one business is
     * reported and does not stop the others. Returns FAILURE if any business failed.
     *
     * With $requiredFeature, businesses whose plan lacks that feature are skipped silently.
     */
    protected function forEachBusiness(callable $fn, ?string $requiredFeature = null): int
    {
        $failed = false;

        foreach (Business::where('is_active', true)->get() as $business) {
            if ($requiredFeature !== null && ! Entitlements::for($business)->hasFeature($requiredFeature)) {
                continue;
            }

            try {
                BusinessContext::run($business, fn () => $fn($business));
            } catch (\Throwable $e) {
                $failed = true;
                report($e);
                $this->error("{$business->name}: failed - {$e->getMessage()}");
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
