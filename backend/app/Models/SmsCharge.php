<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Which allowance or add-on entry paid for the segments of one SMS message. */
class SmsCharge extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    public const SOURCES = ['allowance', 'addon'];

    protected $fillable = ['sms_message_id', 'source', 'subscription_entry_id', 'segments'];

    protected function casts(): array
    {
        return ['segments' => 'integer'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(SmsMessage::class, 'sms_message_id');
    }

    public function subscriptionEntry(): BelongsTo
    {
        return $this->belongsTo(SubscriptionEntry::class);
    }
}
