<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Rent amount and schedule of an agreement from effective_from onwards. */
class RentalTerm extends Model
{
    use BelongsToBusiness;

    public const FREQUENCIES = ['daily', 'weekly'];

    protected $fillable = ['rental_agreement_id', 'effective_from', 'frequency', 'amount', 'due_weekday', 'grace_days', 'created_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'amount' => 'decimal:2', 'due_weekday' => 'integer', 'grace_days' => 'integer'];
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(RentalAgreement::class, 'rental_agreement_id');
    }
}
