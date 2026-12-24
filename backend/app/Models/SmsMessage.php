<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One SMS to one recipient: a sales summary to an administrator or a message to a customer. */
class SmsMessage extends Model
{
    use BelongsToBusiness;

    public const KINDS = ['summary', 'customer', 'rent_payment', 'order_ready', 'debt_reminder'];

    public const STATUSES = ['pending', 'sent', 'failed', 'skipped'];

    protected $fillable = [
        'kind', 'phone', 'user_id', 'client_id', 'message', 'segments', 'status',
        'attempts', 'provider_ref', 'error', 'sent_by', 'period_key', 'rent_payment_id', 'customer_order_id',
    ];

    protected function casts(): array
    {
        return ['segments' => 'integer', 'attempts' => 'integer'];
    }

    public function charges(): HasMany
    {
        return $this->hasMany(SmsCharge::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
