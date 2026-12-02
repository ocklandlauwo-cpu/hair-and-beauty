<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankDeposit extends Model
{
    use BelongsToBusiness;

    /**
     * A deposit's channel is one of:
     * - the code of a bank or cash payment method of the business: the sales of that method on
     *   that shop-day (a business with two banks verifies each bank on its own);
     * - 'mobile': the sales of ALL mobile_money methods of that shop-day together, as before
     *   Project 4 (per-network codes are not channels);
     * - 'saloon': the Saloon Center sales, which carry no payment method.
     */
    public const SALOON_CHANNEL = 'saloon';

    public const MOBILE_CHANNEL = 'mobile';

    public const MOBILE_LABEL = 'Mobile money';

    /** Method types deposited per method code; mobile_money goes through MOBILE_CHANNEL. */
    public const PER_METHOD_TYPES = ['bank', 'cash'];

    /** Deposit keys the pre-Project 4 Sales Report UI reads; the report always includes them. */
    public const LEGACY_REPORT_CHANNELS = ['nmb', 'cash'];

    protected $fillable = ['location_id', 'deposit_date', 'channel', 'amount', 'slip_reference', 'verified_by', 'verified_at'];

    protected function casts(): array
    {
        return [
            'deposit_date' => 'date',
            'amount' => 'decimal:2',
            'verified_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
