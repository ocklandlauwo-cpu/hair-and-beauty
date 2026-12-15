<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A closed collection period (Vehicle V4): a snapshot of expected and collected rent plus the amounts counted. */
class RentReconciliation extends Model
{
    use BelongsToBusiness;

    protected $fillable = [
        'from_date', 'to_date', 'expected', 'collected', 'by_method', 'counted', 'pending_amount', 'notes',
        'closed_by', 'closed_at', 'reopened_by', 'reopened_at', 'reopen_reason',
    ];

    protected function casts(): array
    {
        return [
            'from_date' => 'date', 'to_date' => 'date', 'expected' => 'decimal:2', 'collected' => 'decimal:2',
            'pending_amount' => 'decimal:2', 'by_method' => 'array', 'counted' => 'array',
            'closed_at' => 'datetime', 'reopened_at' => 'datetime',
        ];
    }

    /** Closed (not reopened) reconciliations. */
    public function scopeClosed(Builder $q): Builder
    {
        return $q->whereNull('reopened_at');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }
}
