<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'base_purchase_price' => 'integer',
            'base_sale_price' => 'integer',
            'base_demand' => 'integer',
        ];
    }
}
