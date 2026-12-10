<?php

declare(strict_types=1);

use App\Http\Controllers\Api\RoleController;
use Illuminate\Support\Facades\Route;

Route::middleware('can:usuarios.ajustar_permisos')->controller(RoleController::class)->group(function (): void {
    Route::get('/roles', 'index');
    Route::put('/roles/{role}/permissions/{permission}', 'togglePermission');
    Route::post('/roles', 'storeCustomRole');
    Route::put('/roles/{role}', 'updateCustomRole');
    Route::delete('/roles/{role}', 'destroyCustomRole');
    Route::put('/usuarios/{usuario}/roles-adicionales', 'assignCustomRoles');
});
