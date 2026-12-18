<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A wastage entry (P2-3): pending until the owner approves (stock leaves once) or rejects it. */
class WastageEntry extends Model
{
    use BelongsToBusiness;

    public const REASONS = [
        'printing_error' => 'Printing error', 'paper_jam' => 'Paper jam', 'colour_error' => 'Colour error',
        'damaged_spiral' => 'Damaged spiral', 'damaged_pouch' => 'Damaged pouch', 'test_print' => 'Test print',
        'cancelled_job' => 'Cancelled job', 'internal_use' => 'Internal use', 'other' => 'Other',
    ];

    protected $fillable = [
        'location_id', 'entry_date', 'reason', 'note', 'responsible_user_id', 'asset_id', 'counter', 'pages', 'status', 'total_cost',
        'recorded_by', 'decided_by', 'decided_at', 'decision_note', 'reversed_by', 'reversed_at', 'reverse_note',
    ];

    protected function casts(): array
    {
        return [
            'entry_date' => 'date', 'pages' => 'integer', 'total_cost' => 'decimal:2',
            'decided_at' => 'datetime', 'reversed_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(WastageLine::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
