<?php

declare(strict_types=1);

use Apps\AppController;
use Apps\CodeController;
use Apps\EnvController;
use Apps\WorkController;
use Illuminate\Support\Facades\Route;

// /api/client/servers/{server}/extensions/apps. The panel lets every person of a server through: each action checks its own right.
Route::get('/', [AppController::class, 'show']);
Route::get('/here', [AppController::class, 'here']);
Route::get('/job', [AppController::class, 'job']);
Route::post('/job/stop', [AppController::class, 'stop']);

Route::controller(CodeController::class)->prefix('code')->group(function (): void {
    Route::put('/', 'save')->middleware('throttle:20,1,apps-code');
    Route::delete('/', 'forget');
    Route::post('/look', 'look')->middleware('throttle:12,1,apps-look');
    Route::post('/get', 'get')->middleware('throttle:12,1,apps-get');
    Route::put('/auto', 'auto');
    Route::post('/hook', 'hook')->middleware('throttle:20,1,apps-hook-show');
});

Route::controller(EnvController::class)->prefix('env')->group(function (): void {
    Route::get('/', 'show');
    Route::put('/', 'save');
    Route::post('/reveal', 'reveal')->middleware('throttle:60,1,apps-reveal');
});

Route::controller(WorkController::class)->middleware('throttle:20,1,apps-work')->group(function (): void {
    Route::post('/packages', 'package');
    Route::post('/packages/install', 'install');
    Route::post('/packages/audit', 'audit');
    Route::put('/start', 'start');
    Route::post('/starters', 'starter');
});
