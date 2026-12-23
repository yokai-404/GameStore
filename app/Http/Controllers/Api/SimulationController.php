<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SimulateRequest;
use App\Models\Game;
use App\Services\SimulationService;
use Illuminate\Http\JsonResponse;

class SimulationController extends Controller
{
    /** Симулировать N игровых дней: покупатели, продажи, аренда. */
    public function run(SimulateRequest $request, SimulationService $simulation): JsonResponse
    {
        $seed = $request->validated('seed');

        return response()->json($simulation->simulate(
            Game::current(),
            (int) $request->validated('days'),
            $seed !== null ? (int) $seed : null,
        ));
    }
}
