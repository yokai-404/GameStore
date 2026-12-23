<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Game extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'current_day' => 'integer',
            'owner_wallet' => 'integer',
            'starting_cash' => 'integer',
        ];
    }

    /** Одиночная игра: текущая игра это последняя созданная. */
    public static function current(): self
    {
        return static::query()->latest('id')->firstOrFail();
    }

    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }

    public function operations(): HasMany
    {
        return $this->hasMany(Operation::class);
    }
}
