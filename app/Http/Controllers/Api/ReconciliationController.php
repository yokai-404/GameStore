<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Services\ReconciliationService;
use Illuminate\Http\JsonResponse;

class ReconciliationController extends Controller
{
    public function show(ReconciliationService $reconciliation): JsonResponse
    {
        return response()->json($reconciliation->reconcile(Game::current()));
    }
}
