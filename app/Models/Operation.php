<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Operation extends Model
{
    public const UPDATED_AT = null; // журнал неизменяемый

    public const TYPE_PURCHASE = 'purchase';
    public const TYPE_SALE = 'sale';
    public const TYPE_WITHDRAWAL = 'withdrawal';
    public const TYPE_RENT = 'rent';
    public const TYPE_EXPANSION = 'expansion';
    public const TYPE_TRANSFER = 'transfer';

    public const SOURCE_PLAYER = 'player';
    public const SOURCE_AUTO = 'auto';
    public const SOURCE_SIMULATION = 'simulation';

    public const SOURCES = [self::SOURCE_PLAYER, self::SOURCE_AUTO, self::SOURCE_SIMULATION];

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Операции нельзя изменять: журнал неизменяемый.'));
        static::deleting(fn () => throw new LogicException('Операции нельзя удалять: журнал неизменяемый.'));
    }

    protected function casts(): array
    {
        return [
            'game_day' => 'integer',
            'cash_delta' => 'integer',
            'cash_after' => 'integer',
            'owner_delta' => 'integer',
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(Game::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OperationItem::class);
    }
}
