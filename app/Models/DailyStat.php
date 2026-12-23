<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyStat extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'game_day' => 'integer',
            'demand' => 'integer',
            'sold' => 'integer',
            'lost' => 'integer',
        ];
    }
}
