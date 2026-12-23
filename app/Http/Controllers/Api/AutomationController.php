<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AutomationRunIndexRequest;
use App\Http\Requests\SaveAutomationRuleRequest;
use App\Http\Resources\AutomationRunResource;
use App\Models\AutomationRule;
use App\Models\AutomationRun;
use App\Models\Game;
use App\Models\Stock;
use App\Models\Store;
use App\Services\AutomationService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AutomationController extends Controller
{
    /** Правила автозаказа текущей игры. */
    public function rules(): JsonResponse
    {
        $game = Game::current();

        $rules = AutomationRule::query()
            ->where('game_id', $game->id)
            ->with(['store', 'product'])
            ->orderBy('id')
            ->get();

        $stocks = Stock::query()
            ->whereIn('store_id', $rules->pluck('store_id')->unique())
            ->get()
            ->keyBy(fn (Stock $s) => $s->store_id.':'.$s->product_id);

        return response()->json([
            'available' => in_array($game->stage, ['shop', 'chain'], true),
            'rules' => $rules->map(fn (AutomationRule $r) => $this->ruleData($r, $stocks->get($r->store_id.':'.$r->product_id)))->values(),
        ]);
    }

    /** Создать правило или обновить существующее для пары магазин + товар. */
    public function save(SaveAutomationRuleRequest $request, AutomationService $automation): JsonResponse
    {
        $game = Game::current();
        $v = $request->validated();

        $store = Store::query()->where('game_id', $game->id)->findOrFail($v['store_id']);

        $rule = $automation->saveRule(
            $game,
            $store,
            (int) $v['product_id'],
            (int) $v['threshold'],
            (int) $v['order_quantity'],
            (bool) ($v['is_active'] ?? true),
        );

        $rule->load(['store', 'product']);
        $stock = Stock::query()->where('store_id', $rule->store_id)->where('product_id', $rule->product_id)->first();

        return response()->json($this->ruleData($rule, $stock), $rule->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(AutomationRule $rule): JsonResponse
    {
        abort_unless($rule->game_id === Game::current()->id, 404);

        $rule->delete();

        return response()->json(['deleted' => true]);
    }

    /** Журнал срабатываний: когда правило сработало и что изменило. */
    public function runs(AutomationRunIndexRequest $request): AnonymousResourceCollection
    {
        $v = $request->validated();

        $paginator = AutomationRun::query()
            ->where('game_id', Game::current()->id)
            ->with(['store', 'product'])
            ->when($v['store_id'] ?? null, fn ($q, $id) => $q->where('store_id', $id))
            ->when($v['product_id'] ?? null, fn ($q, $id) => $q->where('product_id', $id))
            ->when($v['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('id')
            ->paginate($v['per_page'] ?? 25)
            ->withQueryString();

        return AutomationRunResource::collection($paginator);
    }

    /** Проверить правила прямо сейчас (на текущий игровой день). */
    public function run(AutomationService $automation): JsonResponse
    {
        $game = Game::current();

        $summary = $automation->runForGame($game, $game->current_day, true);

        $runs = [];

        foreach ($summary['runs'] as $run) {
            $run->loadMissing(['store', 'product']);
            $runs[] = (new AutomationRunResource($run))->resolve();
        }

        $summary['runs'] = $runs;
        $summary['spent_formatted'] = Money::format($summary['spent']);
        $summary['game_day'] = $game->current_day;

        return response()->json($summary);
    }

    private function ruleData(AutomationRule $r, ?Stock $stock): array
    {
        $unit = $stock?->purchase_price;

        return [
            'id' => $r->id,
            'store_id' => $r->store_id,
            'store_name' => $r->store?->name,
            'product_id' => $r->product_id,
            'product_name' => $r->product?->name,
            'emoji' => $r->product?->emoji,
            'threshold' => $r->threshold,
            'order_quantity' => $r->order_quantity,
            'is_active' => $r->is_active,
            'current_stock' => $stock?->quantity,
            'would_trigger' => $stock !== null && $r->is_active && $stock->quantity < $r->threshold,
            'estimated_cost' => $unit !== null ? $unit * $r->order_quantity : null,
            'estimated_cost_formatted' => $unit !== null ? Money::format($unit * $r->order_quantity) : null,
        ];
    }
}
