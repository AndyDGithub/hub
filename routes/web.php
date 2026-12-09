<?php

use Illuminate\Support\Facades\Route;

// API pure : pas de page d'accueil (la vue welcome exigeait un build Vite, inutile ici).
// Santé de l'application : GET /up (bootstrap/app.php).
Route::get('/', fn () => response()->json(['name' => config('app.name'), 'api' => url('/api'), 'mcp' => url('/mcp/hub')]));
