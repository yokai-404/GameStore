<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\TradeRequest;
use App\Http\Requests\TransferRequest;
use App\Http\Requests\WithdrawRequest;
use App\Http\Resources\OperationResource;
use App\Models\Game;
use App\Models\Operation;
use App\Models\Store;
use App\Services\OperationService;
use Illuminate\Http\JsonResponse;

/** Действия игрока. Вся логика в OperationService, здесь только приём запроса и ответ. */
class StoreOperationController extends Controller
{
    public function purchase(TradeRequest $request, Store $store, OperationService $operations): JsonResponse
    {
        $this->ensureCurrentGame($store);

        $operation = $operations->purchase($store, $request->lines(), Operation::SOURCE_PLAYER, $request->validated('note'));

        return $this->respond($operation);
    }

    public function sale(TradeRequest $request, Store $store, OperationService $operations): JsonResponse
    {
        $this->ensureCurrentGame($store);

        $operation = $operations->sale($store, $request->lines(), Operation::SOURCE_PLAYER, $request->validated('note'));

        return $this->respond($operation);
    }

    public function withdraw(WithdrawRequest $request, Store $store, OperationService $operations): JsonResponse
    {
        $this->ensureCurrentGame($store);

        $operation = $operations->withdraw($store, (int) $request->validated('amount'), $request->validated('note'));

        return $this->respond($operation);
    }

    public function transfer(TransferRequest $request, Store $store, OperationService $operations): JsonResponse
    {
        $this->ensureCurrentGame($store);

        $to = Store::query()->where('game_id', $store->game_id)->findOrFail($request->validated('to_store_id'));

        $result = $operations->transfer($store, $to, (int) $request->validated('amount'), $request->validated('note'));

        foreach ($result as $operation) {
            $operation->loadMissing(['store', 'items.product']);
        }

        return response()->json([
            'out' => (new OperationResource($result['out']))->resolve(),
            'in' => (new OperationResource($result['in']))->resolve(),
        ], 201);
    }

    private function ensureCurrentGame(Store $store): void
    {
        abort_unless($store->game_id === Game::current()->id, 404);
    }

    private function respond(Operation $operation): JsonResponse
    {
        $operation->loadMissing(['store', 'items.product']);

        return (new OperationResource($operation))->response()->setStatusCode(201);
    }
}
