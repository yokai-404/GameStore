<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdaptationLog extends Model
{
    public $timestamps = false;

    public const KIND_UPDATE = 'update';
    public const KIND_RESET = 'reset';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'game_day' => 'integer',
            'old_permille' => 'integer',
            'new_permille' => 'integer',
            'demand' => 'integer',
            'sold' => 'integer',
            'lost' => 'integer',
            'fill_permille' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
