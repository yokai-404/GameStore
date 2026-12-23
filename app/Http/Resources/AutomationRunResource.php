<?php

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\AutomationRun */
class AutomationRunResource extends JsonResource
{
    public const LABELS = [
        'ordered' => 'Заказано',
        'skipped_funds' => 'Не хватило денег',
        'failed' => 'Ошибка',
    ];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'rule_id' => $this->rule_id,
            'store_id' => $this->store_id,
            'store_name' => $this->whenLoaded('store', fn () => $this->store->name),
            'product_id' => $this->product_id,
            'product_name' => $this->whenLoaded('product', fn () => $this->product->name),
            'emoji' => $this->whenLoaded('product', fn () => $this->product->emoji),
            'game_day' => $this->game_day,
            'status' => $this->status,
            'status_label' => self::LABELS[$this->status] ?? $this->status,
            'stock_before' => $this->stock_before,
            'stock_after' => $this->stock_after,
            'quantity_ordered' => $this->quantity_ordered,
            'cost' => $this->cost,
            'cost_formatted' => Money::format($this->cost),
            'cash_before' => $this->cash_before,
            'cash_before_formatted' => Money::format($this->cash_before),
            'cash_after' => $this->cash_after,
            'cash_after_formatted' => $this->cash_after !== null ? Money::format($this->cash_after) : null,
            'operation_id' => $this->operation_id,
            'message' => $this->message,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
