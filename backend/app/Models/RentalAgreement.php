<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The rent agreed for one vehicle assignment; its terms hold the rent history. */
class RentalAgreement extends Model
{
    use BelongsToBusiness;

    /** Name of the global scope that leaves cancelled agreements out (they were entered by mistake). */
    public const NOT_CANCELLED = 'not_cancelled';

    protected static function booted(): void
    {
        // Cancelled agreements count nowhere (lists, dashboard, reports, portal, reconciliation, payments).
        // Screens that show them on purpose use withoutGlobalScope(self::NOT_CANCELLED).
        static::addGlobalScope(self::NOT_CANCELLED, fn (Builder $q) => $q->where($q->getModel()->qualifyColumn('status'), '<>', 'cancelled'));
    }

    /** The agreement whatever its status, cancelled included (its own page, the Cancelled filter). */
    public static function anyStatus(): Builder
    {
        return static::withoutGlobalScope(self::NOT_CANCELLED);
    }

    public const STATUSES = ['active', 'ended', 'completed'];

    /** rent: open-ended; rent_to_own: instalments toward contract_total, then ownership transfer. */
    public const KINDS = ['rent', 'rent_to_own'];

    protected $fillable = [
        'vehicle_assignment_id', 'vehicle_id', 'driver_id', 'starts_on', 'ends_on', 'status',
        'deposit_amount', 'notes', 'created_by', 'ended_by',
        'kind', 'contract_total', 'purchase_deposit', 'cash_value',
        'transferred_on', 'transfer_reference', 'transfer_notes', 'transferred_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date', 'ends_on' => 'date', 'deposit_amount' => 'decimal:2',
            'contract_total' => 'decimal:2', 'purchase_deposit' => 'decimal:2', 'cash_value' => 'decimal:2',
            'transferred_on' => 'date', 'cancelled_at' => 'datetime',
            'deposit_refunded' => 'decimal:2', 'deposit_deducted' => 'decimal:2', 'deposit_settled_on' => 'date', 'deposit_settled_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(VehicleAssignment::class, 'vehicle_assignment_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function terms(): HasMany
    {
        return $this->hasMany(RentalTerm::class)->orderBy('effective_from');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(RentPayment::class);
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(RentalCorrection::class);
    }
}
