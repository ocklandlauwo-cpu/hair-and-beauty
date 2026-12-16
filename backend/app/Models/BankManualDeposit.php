<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

/** Money put into the bank by hand (not from sales): counts as Money In. */
class BankManualDeposit extends Model
{
    use BelongsToBusiness;

    protected $fillable = ['amount', 'deposit_date', 'reason', 'recorded_by'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'deposit_date' => 'date',
        ];
    }
}
