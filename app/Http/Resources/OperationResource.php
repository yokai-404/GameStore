<?php

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Operation */
class OperationResource extends JsonResource
{
    public const LABELS = [
        'purchase' => 'Закупка',
        'sale' => 'Продажа',
        'withdrawal' => 'Вывод себе',
        'rent' => 'Аренда',
        'expansion' => 'Расширение',
        'transfer' => 'Перевод',
    ];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'type_label' => self::LABELS[$this->type] ?? $this->type,
            'store_id' => $this->store_id,
            'store_name' => $this->whenLoaded('store', fn () => $this->store->name),
            'game_day' => $this->game_day,
            'source' => $this->source,
            'note' => $this->note,
            'cash_delta' => $this->cash_delta,
            'cash_delta_formatted' => Money::format($this->cash_delta),
            'cash_after' => $this->cash_after,
            'cash_after_formatted' => Money::format($this->cash_after),
            'owner_delta' => $this->owner_delta,
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'product_name' => $i->product?->name,
                'emoji' => $i->product?->emoji,
                'quantity' => $i->quantity,
                'unit_price' => $i->unit_price,
                'unit_price_formatted' => Money::format($i->unit_price),
                'line_total' => $i->line_total,
                'line_total_formatted' => Money::format($i->line_total),
                'stock_delta' => $i->stock_delta,
                'stock_after' => $i->stock_after,
            ])->values()),
        ];
    }
}
