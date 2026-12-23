<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\OpenStoreRequest;
use App\Http\Requests\UpgradeShopRequest;
use App\Models\Game;
use App\Models\Store;
use App\Services\ProgressionService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;

class ProgressionController extends Controller
{
    /** Этап, показатели и условия следующего перехода. */
    public function status(ProgressionService $progression): JsonResponse
    {
        return response()->json($progression->status(Game::current()));
    }

    /** Ларёк -> Магазин. */
    public function upgradeToShop(UpgradeShopRequest $request, ProgressionService $progression): JsonResponse
    {
        $game = Game::current();
        $store = Store::query()->where('game_id', $game->id)->findOrFail($request->validated('store_id'));

        $store = $progression->upgradeToShop($game, $store);

        return response()->json([
            'store' => $this->storeData($store),
            'progression' => $progression->status($game->fresh()),
        ]);
    }

    /** Открыть новую точку сети. */
    public function openStore(OpenStoreRequest $request, ProgressionService $progression): JsonResponse
    {
        $game = Game::current();
        $payer = Store::query()->where('game_id', $game->id)->findOrFail($request->validated('payer_store_id'));

        $store = $progression->openStore($game, $payer, $request->validated('name'));

        return response()->json([
            'store' => $this->storeData($store),
            'progression' => $progression->status($game->fresh()),
        ], 201);
    }

    private function storeData(Store $store): array
    {
        return [
            'id' => $store->id,
            'name' => $store->name,
            'type' => $store->type,
            'opened_day' => $store->opened_day,
            'cash' => $store->cash,
            'cash_formatted' => Money::format($store->cash),
        ];
    }
}
