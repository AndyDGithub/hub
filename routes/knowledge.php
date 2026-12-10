<?php

use App\Http\Controllers\KnowledgeController;
use Illuminate\Support\Facades\Route;

// Base de connaissance (megadoc, résolutions). content.read lit tout ; content.read.public (agent
// du portfolio) ne voit que les fiches marquées public — filtré dans KnowledgeController.
Route::prefix('knowledge')->middleware(['jwt.auth', 'not_banned'])->group(function () {
    Route::middleware('permission:content.read|content.read.public')->group(function () {
        Route::get('/search', [KnowledgeController::class, 'search'])->middleware('throttle:60,1');
        Route::get('/{slug}', [KnowledgeController::class, 'show']);
    });
    Route::post('/resolutions', [KnowledgeController::class, 'record'])
        ->middleware(['permission:content.create', 'throttle:30,1']);
});
