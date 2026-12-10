<?php

use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware(['jwt.auth', 'not_banned'])->group(function () {
    Route::get('/me', fn () => response()->json([
        'user' => request()->user()?->load('roles', 'permissions'),
    ]));

    // Gestion des comptes (admin, maintainer). Le rôle attribuable est restreint dans
    // UserController::store (config hub.assignable_roles).
    Route::middleware('permission:user.manage')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store'])->middleware('throttle:20,1');
        Route::post('/users/{id}/ban', [UserController::class, 'ban'])->middleware('throttle:20,1');
        Route::post('/users/{id}/unban', [UserController::class, 'unban'])->middleware('throttle:20,1');
    });

    // Journal d'audit complet : admin seulement (il contient IP et activité de tout le monde).
    Route::get('/audit-logs', [AuditLogController::class, 'index'])->middleware('permission:admin.sensitive');
});
