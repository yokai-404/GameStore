<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdaptationParam extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'multiplier_permille' => 'integer',
            'observations' => 'integer',
            'updated_day' => 'integer',
        ];
    }
}
