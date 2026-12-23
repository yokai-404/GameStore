<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdaptationLogIndexRequest;
use App\Http\Resources\AdaptationLogResource;
use App\Models\AdaptationLog;
use App\Models\Game;
use App\Services\AdaptationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AdaptationController extends Controller
{
    /** Текущие коэффициенты спроса, начальные значения и правило изменения. */
    public function show(AdaptationService $adaptation): JsonResponse
    {
        return response()->json($adaptation->status(Game::current()));
    }

    /** Журнал адаптации: что изменилось и по каким данным. */
    public function log(AdaptationLogIndexRequest $request): AnonymousResourceCollection
    {
        $v = $request->validated();

        $paginator = AdaptationLog::query()
            ->where('game_id', Game::current()->id)
            ->with(['store', 'product'])
            ->when($v['store_id'] ?? null, fn ($q, $id) => $q->where('store_id', $id))
            ->when($v['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
            ->when($v['kind'] ?? null, fn ($q, $kind) => $q->where('kind', $kind))
            ->orderByDesc('id')
            ->paginate($v['per_page'] ?? 25)
            ->withQueryString();

        return AdaptationLogResource::collection($paginator);
    }

    /** Сбросить адаптацию к начальным значениям. Операции и история продаж не меняются. */
    public function reset(AdaptationService $adaptation): JsonResponse
    {
        $game = Game::current();
        $cleared = $adaptation->reset($game);

        return response()->json([
            'reset' => true,
            'params_cleared' => $cleared,
            'state' => $adaptation->status($game->fresh()),
        ]);
    }
}
