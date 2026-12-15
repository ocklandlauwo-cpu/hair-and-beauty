<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A dated expiry or due item on a vehicle, e.g. insurance or road licence (Vehicle V5). */
class FleetReminder extends Model
{
    use BelongsToBusiness;

    protected $attributes = ['remind_days_before' => 14];

    public const KINDS = ['insurance', 'road_licence', 'permit', 'inspection', 'service', 'other'];

    public const LABELS = [
        'insurance' => 'Insurance', 'road_licence' => 'Road licence', 'permit' => 'Permit',
        'inspection' => 'Inspection', 'service' => 'Service', 'other' => 'Reminder',
    ];

    protected $fillable = [
        'vehicle_id', 'kind', 'title', 'due_on', 'remind_days_before', 'notes', 'done_at', 'done_by', 'done_note', 'created_by',
    ];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'done_at' => 'datetime', 'remind_days_before' => 'integer'];
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('done_at');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    /** The title shown: the one given, else the kind's label. */
    public function displayTitle(): string
    {
        return $this->title ?: self::LABELS[$this->kind];
    }
}
