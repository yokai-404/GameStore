<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AutomationRun extends Model
{
    public const UPDATED_AT = null;

    public const STATUS_ORDERED = 'ordered';
    public const STATUS_SKIPPED_FUNDS = 'skipped_funds';
    public const STATUS_FAILED = 'failed';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'game_day' => 'integer',
            'stock_before' => 'integer',
            'stock_after' => 'integer',
            'quantity_ordered' => 'integer',
            'cost' => 'integer',
            'cash_before' => 'integer',
            'cash_after' => 'integer',
            'operation_id' => 'integer',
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
