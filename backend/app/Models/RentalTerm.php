<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Rent amount and schedule of an agreement from effective_from onwards. */
class RentalTerm extends Model
{
    use BelongsToBusiness;

    public const FREQUENCIES = ['daily', 'weekly', 'monthly'];

    protected $fillable = ['rental_agreement_id', 'effective_from', 'frequency', 'amount', 'due_weekday', 'due_day', 'grace_days', 'created_by'];

    protected function casts(): array
    {
        return ['effective_from' => 'date', 'amount' => 'decimal:2', 'due_weekday' => 'integer', 'due_day' => 'integer', 'grace_days' => 'integer'];
    }

    /**
     * The schedule fields that belong to a frequency: due_weekday for weekly, due_day for monthly,
     * neither for daily.
     *
     * @param  array{frequency: string, due_weekday?: ?int, due_day?: ?int}  $v
     * @return array{due_weekday: ?int, due_day: ?int}
     */
    public static function scheduleFields(array $v): array
    {
        return [
            'due_weekday' => $v['frequency'] === 'weekly' && isset($v['due_weekday']) ? (int) $v['due_weekday'] : null,
            'due_day' => $v['frequency'] === 'monthly' && isset($v['due_day']) ? (int) $v['due_day'] : null,
        ];
    }

    public function agreement(): BelongsTo
    {
        return $this->belongsTo(RentalAgreement::class, 'rental_agreement_id');
    }
}
