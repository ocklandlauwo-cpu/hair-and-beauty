<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An issued version of an agreement's contract: a frozen snapshot of its PDF, and its approval. */
class RentalContract extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['issued', 'approved', 'superseded'];

    protected $fillable = ['rental_agreement_id', 'version', 'snapshot', 'status', 'issued_by', 'issued_at', 'approved_by', 'approved_at'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'snapshot' => 'array', 'issued_at' => 'datetime', 'approved_at' => 'datetime'];
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(RentalAgreement::class, 'rental_agreement_id');
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
