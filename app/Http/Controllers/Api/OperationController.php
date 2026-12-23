<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\OperationIndexRequest;
use App\Http\Resources\OperationResource;
use App\Models\Game;
use App\Models\Operation;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OperationController extends Controller
{
    /** Журнал операций: фильтры, поиск, пагинация. */
    public function index(OperationIndexRequest $request): AnonymousResourceCollection
    {
        $v = $request->validated();
        $game = Game::current();
        $search = $v['q'] ?? null;

        $paginator = Operation::query()
            ->where('game_id', $game->id)
            ->with(['store', 'items.product'])
            ->when($v['store_id'] ?? null, fn ($q, $id) => $q->where('store_id', $id))
            ->when($v['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($v['source'] ?? null, fn ($q, $source) => $q->where('source', $source))
            ->when($v['from_day'] ?? null, fn ($q, $day) => $q->where('game_day', '>=', $day))
            ->when($v['to_day'] ?? null, fn ($q, $day) => $q->where('game_day', '<=', $day))
            ->when($v['product_id'] ?? null, fn ($q, $id) => $q->whereHas('items', fn ($i) => $i->where('product_id', $id)))
            ->when($search, fn ($q) => $q->where(function ($w) use ($search) {
                $w->where('note', 'like', '%'.$search.'%')
                    ->orWhereHas('items.product', fn ($p) => $p->where('name', 'like', '%'.$search.'%'));
            }))
            ->orderBy('id', $v['order'] ?? 'desc')
            ->paginate($v['per_page'] ?? 25)
            ->withQueryString();

        return OperationResource::collection($paginator);
    }
}
