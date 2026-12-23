<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Models\Game;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    /** Отчёт за период в игровых днях. По умолчанию: с 1-го дня по текущий. */
    public function show(ReportRequest $request, ReportService $reports): JsonResponse
    {
        $game = Game::current();
        $v = $request->validated();

        return response()->json($reports->report(
            $game,
            $v['from_day'] ?? 1,
            $v['to_day'] ?? $game->current_day,
            $v['store_id'] ?? null,
        ));
    }
}
