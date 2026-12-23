<?php

use App\Http\Controllers\Api\AdaptationController;
use App\Http\Controllers\Api\AutomationController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\OperationController;
use App\Http\Controllers\Api\ProgressionController;
use App\Http\Controllers\Api\ReconciliationController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SimulationController;
use App\Http\Controllers\Api\StoreOperationController;
use Illuminate\Support\Facades\Route;

Route::get('/state', [GameController::class, 'state']);
Route::get('/operations', [OperationController::class, 'index']);
Route::get('/report', [ReportController::class, 'show']);
Route::get('/reconciliation', [ReconciliationController::class, 'show']);

Route::get('/progression', [ProgressionController::class, 'status']);
Route::post('/progression/shop', [ProgressionController::class, 'upgradeToShop']);
Route::post('/stores', [ProgressionController::class, 'openStore']);

Route::post('/stores/{store}/purchase', [StoreOperationController::class, 'purchase']);
Route::post('/stores/{store}/sale', [StoreOperationController::class, 'sale']);
Route::post('/stores/{store}/withdraw', [StoreOperationController::class, 'withdraw']);
Route::post('/stores/{store}/transfer', [StoreOperationController::class, 'transfer']);

Route::post('/simulate', [SimulationController::class, 'run']);

Route::get('/automation/rules', [AutomationController::class, 'rules']);
Route::post('/automation/rules', [AutomationController::class, 'save']);
Route::delete('/automation/rules/{rule}', [AutomationController::class, 'destroy']);
Route::get('/automation/runs', [AutomationController::class, 'runs']);
Route::post('/automation/run', [AutomationController::class, 'run']);

Route::get('/adaptation', [AdaptationController::class, 'show']);
Route::get('/adaptation/log', [AdaptationController::class, 'log']);
Route::post('/adaptation/reset', [AdaptationController::class, 'reset']);
