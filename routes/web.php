<?php

use Illuminate\Support\Facades\Route;

foreach (config('tenancy.central_domains') as $domain) {
    Route::domain($domain)->get('/', function () {
        return response()->json([
            'contexto' => 'central',
            'plataforma' => config('app.name'),
            'colegios' => \App\Models\Tenant::count(),
        ]);
    })->middleware(['auth:sanctum', 'platform']);
}
