<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Audit row of one corrected field of an agreement or term. Only created_at, no updates. */
class RentalCorrection extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    protected $fillable = ['rental_agreement_id', 'rental_term_id', 'field', 'old_value', 'new_value', 'reason', 'corrected_by'];

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(RentalAgreement::class, 'rental_agreement_id');
    }

    public function term(): BelongsTo
    {
        return $this->belongsTo(RentalTerm::class, 'rental_term_id');
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }
}
