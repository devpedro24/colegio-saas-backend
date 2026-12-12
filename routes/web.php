<?php

use Illuminate\Support\Facades\Route;

Route::domain(config('frontend.platform_domain'))->get('/', function () {
    return response()->json([
        'contexto' => 'central',
        'plataforma' => config('app.name'),
        'colegios' => \App\Models\Tenant::count(),
    ]);
})->middleware(['auth:sanctum', 'platform']);
