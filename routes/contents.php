<?php

use App\Http\Controllers\CourseController;
use App\Http\Controllers\DocController;
use App\Http\Controllers\ExerciceController;
use Illuminate\Support\Facades\Route;

// Contenus : rien n'est public (hub sur invitation). Chaque action exige une permission précise,
// jamais un rôle : ajouter un rôle ne demande ainsi aucun changement ici.
$contents = ['docs' => DocController::class, 'courses' => CourseController::class, 'exercices' => ExerciceController::class];

foreach ($contents as $prefix => $controller) {
    Route::prefix($prefix)->middleware(['jwt.auth', 'not_banned'])->group(function () use ($controller) {
        Route::get('/', [$controller, 'index'])->middleware('permission:content.read');
        Route::get('/{slug}', [$controller, 'show'])->middleware('permission:content.read');
        Route::post('/', [$controller, 'store'])->middleware('permission:content.create');
        Route::patch('/{id}', [$controller, 'update'])->middleware('permission:content.update');
        Route::delete('/{id}', [$controller, 'destroy'])->middleware('permission:content.delete');
    });
}
