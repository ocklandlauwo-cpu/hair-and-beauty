<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A stationery customer order (P2-4): quotation → confirmed → in progress → completed (a sale) → delivered. */
class CustomerOrder extends Model
{
    use BelongsToBusiness;

    public const STATUSES = ['quotation', 'confirmed', 'in_progress', 'completed', 'delivered', 'cancelled'];

    /** Statuses in which payments may be taken. */
    public const PAYABLE = ['confirmed', 'in_progress', 'completed', 'delivered'];

    /** Statuses that count as customer debt when a balance is left. */
    public const DEBT = ['completed', 'delivered'];

    protected $fillable = [
        'location_id', 'client_id', 'status', 'due_date', 'assigned_user_id', 'notes', 'total', 'sale_id', 'created_by',
        'confirmed_at', 'completed_at', 'completed_by', 'delivered_at', 'delivered_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'ready_sms_at', 'ready_sms_error',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date', 'total' => 'decimal:2',
            'confirmed_at' => 'datetime', 'completed_at' => 'datetime', 'delivered_at' => 'datetime', 'cancelled_at' => 'datetime', 'ready_sms_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CustomerOrderLine::class);
    }

    /** Order ready and debt reminder SMS (P3-1). */
    public function smsMessages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /** Money received so far: payments less refunds, voided ones left out. */
    public function paid(): string
    {
        $sum = $this->relationLoaded('payments')
            ? $this->payments->whereNull('voided_at')->sum(fn ($p) => (float) $p->amount)
            : (float) $this->payments()->whereNull('voided_at')->sum('amount');

        return number_format($sum, 2, '.', '');
    }

    public function balance(): string
    {
        return bcsub((string) $this->total, $this->paid(), 2);
    }
}
