<?php

namespace App\Http\Resources;

use App\Services\AdaptationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\AdaptationLog */
class AdaptationLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isUpdate = $this->kind === 'update';
        $name = $this->whenLoaded('product', fn () => $this->product?->name);
        $pct = $this->fill_permille !== null ? intdiv($this->fill_permille, 10) : null;

        $message = $isUpdate
            ? sprintf(
                '%s: спрос ×%s → ×%s. Продано %d из %d (%d%%), упущено %d.',
                is_string($name) ? $name : 'Товар',
                AdaptationService::format((int) $this->old_permille),
                AdaptationService::format((int) $this->new_permille),
                $this->sold,
                $this->demand,
                $pct,
                $this->lost,
            )
            : $this->note;

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'game_day' => $this->game_day,
            'store_id' => $this->store_id,
            'store_name' => $this->whenLoaded('store', fn () => $this->store?->name),
            'product_id' => $this->product_id,
            'product_name' => $name,
            'emoji' => $this->whenLoaded('product', fn () => $this->product?->emoji),
            'old_permille' => $this->old_permille,
            'new_permille' => $this->new_permille,
            'old_multiplier' => $this->old_permille !== null ? AdaptationService::format($this->old_permille) : null,
            'new_multiplier' => $this->new_permille !== null ? AdaptationService::format($this->new_permille) : null,
            'demand' => $this->demand,
            'sold' => $this->sold,
            'lost' => $this->lost,
            'fill_percent' => $pct,
            'message' => $message,
        ];
    }
}
