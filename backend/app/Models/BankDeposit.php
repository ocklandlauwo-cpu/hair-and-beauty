<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankDeposit extends Model
{
    use BelongsToBusiness;

    /**
     * A deposit's channel is a payment method code of the business (the sales of that method on
     * that shop-day), or 'saloon' (the Saloon Center sales, which carry no payment method).
     */
    public const SALOON_CHANNEL = 'saloon';

    /**
     * Before Project 4 one 'mobile' deposit covered every mobile money method of a shop-day. Such
     * rows are kept and shown as they are; no new 'mobile' deposit can be made.
     */
    public const LEGACY_MOBILE_CHANNEL = 'mobile';

    public const LEGACY_MOBILE_LABEL = 'Mobile money (all networks)';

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
