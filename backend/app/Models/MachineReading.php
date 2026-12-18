<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One machine counter's reading for one day (P2-2). Locked once reviewed. */
class MachineReading extends Model
{
    use BelongsToBusiness;

    public const COUNTERS = ['bw' => 'Black & white', 'colour' => 'Colour'];

    protected $fillable = [
        'asset_id', 'reading_date', 'counter', 'opening', 'closing', 'internal_use', 'meter_reset', 'note',
        'recorded_by', 'reviewed_by', 'reviewed_at', 'review_note', 'reviewed_figures',
    ];

    protected function casts(): array
    {
        return [
            'reading_date' => 'date', 'opening' => 'integer', 'closing' => 'integer', 'internal_use' => 'integer',
            'meter_reset' => 'boolean', 'reviewed_at' => 'datetime', 'reviewed_figures' => 'array',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function edits(): HasMany
    {
        return $this->hasMany(MachineReadingEdit::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
