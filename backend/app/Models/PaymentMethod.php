<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A way a business takes payment. `code` is stable and is what sales.payment_method and
 * bank_deposits.channel store; the name, type, order and on/off state may change at any time.
 * Reads go through the business scope (and RLS), so every lookup here is the current business's.
 */
class PaymentMethod extends Model
{
    use BelongsToBusiness;

    public const TYPES = ['mobile_money', 'bank', 'cash'];

    public const CODE_MAX = 30;

    /** Codes a method never gets: bank deposit channels that are not payment methods. */
    public const RESERVED_CODES = ['saloon', 'mobile'];

    protected $fillable = ['code', 'name', 'type', 'is_active', 'sort_order'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'business_id' => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /** Whether $code is an active method of the current business. */
    public static function isActiveCode(mixed $code): bool
    {
        return is_string($code) && $code !== '' && static::active()->where('code', $code)->exists();
    }

    /** @return Collection<string, self> every method of the current business (on or off), in order, keyed by code */
    public static function byCode(): Collection
    {
        return static::ordered()->get()->keyBy('code');
    }

    /**
     * A new code from a name: lowercase slug with underscores, at most 30 characters, made unique
     * within the business (on or off) with a numeric suffix (_2, _3, ...). Reserved codes count as taken.
     */
    public static function codeFor(string $name): string
    {
        $base = Str::limit(trim(Str::slug($name, '_'), '_'), self::CODE_MAX, '');
        $base = trim($base, '_') === '' ? 'method' : rtrim($base, '_');

        $taken = static::query()->pluck('code')->merge(self::RESERVED_CODES)->flip();

        $code = $base;
        for ($n = 2; $taken->has($code); $n++) {
            $suffix = "_{$n}";
            $code = rtrim(substr($base, 0, self::CODE_MAX - strlen($suffix)), '_').$suffix;
        }

        return $code;
    }

    /** @return array{id: int, code: string, name: string, type: string, is_active: bool, sort_order: int} */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type,
            'is_active' => $this->is_active,
            'sort_order' => $this->sort_order,
        ];
    }
}
