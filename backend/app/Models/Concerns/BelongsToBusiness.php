<?php

namespace App\Models\Concerns;

use App\Models\Business;
use App\Support\BusinessContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Scopes a model to the current business. The scope is a no-op while no business
 * context is set (e.g. Sanctum resolving the user before middleware runs); tenant
 * tables stay protected by row level security regardless.
 */
trait BelongsToBusiness
{
    public static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope('business', function (Builder $builder) {
            $id = BusinessContext::id();
            if ($id !== null) {
                $builder->where($builder->getModel()->qualifyColumn('business_id'), $id);
            }
        });

        static::creating(function (Model $model) {
            if (empty($model->business_id) && $model->shouldAssignBusiness() && BusinessContext::id() !== null) {
                $model->business_id = BusinessContext::id();
            }
        });
    }

    /** Models with rows that must stay business-less (platform users) override this. */
    public function shouldAssignBusiness(): bool
    {
        return true;
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
