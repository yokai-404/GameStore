<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Support\Money;
use Illuminate\Http\JsonResponse;

class GameController extends Controller
{
    /** Текущее состояние: игра, магазины, деньги, остатки и цены. */
    public function state(): JsonResponse
    {
        $game = Game::current()->load(['stores.stocks.product']);

        return response()->json([
            'game' => [
                'id' => $game->id,
                'current_day' => $game->current_day,
                'stage' => $game->stage,
                'starting_cash' => $game->starting_cash,
                'owner_wallet' => $game->owner_wallet,
                'owner_wallet_formatted' => Money::format($game->owner_wallet),
            ],
            'stores' => $game->stores->map(fn ($store) => [
                'id' => $store->id,
                'name' => $store->name,
                'type' => $store->type,
                'opened_day' => $store->opened_day,
                'cash' => $store->cash,
                'cash_formatted' => Money::format($store->cash),
                'stocks' => $store->stocks->sortBy('product_id')->values()->map(fn ($stock) => [
                    'product_id' => $stock->product_id,
                    'name' => $stock->product->name,
                    'emoji' => $stock->product->emoji,
                    'quantity' => $stock->quantity,
                    'purchase_price' => $stock->purchase_price,
                    'purchase_price_formatted' => Money::format($stock->purchase_price),
                    'sale_price' => $stock->sale_price,
                    'sale_price_formatted' => Money::format($stock->sale_price),
                ]),
            ])->values(),
        ]);
    }
}
