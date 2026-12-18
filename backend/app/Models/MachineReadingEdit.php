<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One correction of a machine reading: who changed it, and its values before and after. Append-only. */
class MachineReadingEdit extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;

    protected $fillable = ['machine_reading_id', 'changed_by', 'before', 'after'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
