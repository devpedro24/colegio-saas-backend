<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactOptionsController;
use App\Http\Controllers\Api\IngresoPublicController;
use App\Http\Controllers\Api\LoginAppearanceController;
use App\Http\Controllers\Api\MfaController;
use App\Http\Controllers\Api\OnboardingController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\UserController;
use App\Http\Middleware\EnsureMfaReady;
use App\Http\Middleware\EnsureOnboardingComplete;
use App\Http\Middleware\EnsureTenantActive;
use App\Http\Middleware\InitializeTenancyByDomainOrSubdomain;
use App\Http\Middleware\RequireOpaqueAcademicContract;
use App\Http\Middleware\UseSchoolAccount;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

/*
|--------------------------------------------------------------------------
| Rutas del Tenant (colegio)
|--------------------------------------------------------------------------
|
| Se resuelven por subdominio: <slug>.<dominio-central>. La identidad del
| tenant se infiere del subdominio ANTES de tocar la BD del colegio
| (RN-AU-001). PreventAccessFromCentralDomains impide que estas rutas
| respondan en el dominio central de la plataforma.
|
*/

Route::middleware([
    'web',
    InitializeTenancyByDomainOrSubdomain::class,
    PreventAccessFromCentralDomains::class,
])->group(function () {
    // Endpoint de diagnostico: confirma en que tenant estamos y con que BD.
    Route::get('/', function () {
        /** @var Tenant $tenant */
        $tenant = tenant();

        return response()->json([
            'contexto' => 'tenant',
            'colegio' => $tenant->name,
            'slug' => $tenant->slug,
            'plan' => $tenant->plan,
            'estado' => $tenant->status,
        ]);
    });
});

/*
|--------------------------------------------------------------------------
| API del Tenant (stateless, token Sanctum)
|--------------------------------------------------------------------------
|
| Se resuelve el tenant por subdominio ANTES de autenticar, para que el token
| se busque en la BD del colegio. Todo bajo /api.
|
*/
Route::middleware([
    'api',
    InitializeTenancyByDomainOrSubdomain::class,
    PreventAccessFromCentralDomains::class,
    EnsureTenantActive::class,
])->prefix('api')->group(function () {
    // Login del colegio (rector, coordinador, etc.).
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:account-security');
    Route::post('/forgot-password', [PasswordResetController::class, 'forgot'])->middleware('throttle:account-security');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:account-security');
    Route::post('/forgot-password/otp', [PasswordResetController::class, 'forgotOtp'])->middleware('throttle:account-security');
    Route::post('/reset-password/otp', [PasswordResetController::class, 'resetOtp'])->middleware('throttle:account-security');

    // Callback de Google (anclar cuenta): PUBLICO (lo llama Google tras el
    // consentimiento). No puede ir bajo auth:sanctum.
    Route::get('/account/google/callback', [AccountController::class, 'googleCallback']);

    // Ruta PUBLICA para verificar que el tenant existe (el frontend la usa
    // antes de mostrar el login: si devuelve 404, la URL no pertenece a
    // ningun colegio registrado).
    Route::get('/tenant-status', fn () => response()->json(['ok' => true]));
    Route::get('/branding/logo', [OnboardingController::class, 'logo']);
    Route::get('/branding/login', [LoginAppearanceController::class, 'publicShow']);
    Route::get('/branding/login/image', [LoginAppearanceController::class, 'publicImage']);
    Route::post('/constancias/verificar', function (Request $request) {
        $code = $request->input('codigo');
        $record = is_string($code) && strlen($code) <= 64 ? \App\Services\Ingreso\CertificateVerification::lookup($code) : null;
        return response()->json(['data' => $record], $record ? 200 : 404, ['Cache-Control' => 'private, no-store']);
    })->middleware('throttle:20,1');

    Route::prefix('ingreso-publico')->middleware(RequireOpaqueAcademicContract::class)->controller(IngresoPublicController::class)->group(function () {
        Route::get('/catalogo', 'catalog')->middleware('throttle:60,1');
        Route::get('/ubicaciones', 'geography')->middleware('throttle:60,1');
        Route::get('/indicativos', 'contactOptions')->middleware('throttle:60,1');
        Route::get('/campanas/{campaign}', 'campaignDetail')->middleware('throttle:60,1');
        Route::post('/consultar', 'consult')->middleware('throttle:ingreso-access');
        Route::post('/{campaign}/iniciar', 'start')->middleware('throttle:ingreso-access');
        Route::get('/solicitud', 'show')->middleware('throttle:60,1');
        Route::post('/solicitud/renovacion', 'renewal')->middleware('throttle:ingreso-access');
        Route::put('/solicitud', 'save')->middleware('throttle:30,1');
        Route::post('/solicitud', 'save')->middleware('throttle:ingreso-upload');
        Route::put('/solicitud/borrador', 'draft')->middleware('throttle:60,1');
        Route::post('/salir', 'logout');
        Route::post('/documentos/{requirement}', 'upload')->middleware('throttle:ingreso-upload');
        Route::delete('/documentos/{requirement}', 'removeDocument')->middleware('throttle:30,1');
        Route::get('/documentos/{document}', 'download')->middleware('throttle:60,1');
    });

    Route::middleware(['auth:sanctum', EnsureMfaReady::class, UseSchoolAccount::class])->group(function () {
        Route::get('/support/tickets', [\App\Http\Controllers\Api\SupportTicketController::class, 'index']);
        Route::post('/support/tickets', [\App\Http\Controllers\Api\SupportTicketController::class, 'store'])->middleware('throttle:support-create');
        Route::get('/support/tickets/{token}', [\App\Http\Controllers\Api\SupportTicketController::class, 'show']);
        Route::post('/support/tickets/{token}/messages', [\App\Http\Controllers\Api\SupportTicketController::class, 'reply'])->middleware('throttle:support-reply');
        Route::put('/support/tickets/{token}/state', [\App\Http\Controllers\Api\SupportTicketController::class, 'state'])->middleware('throttle:support-state');
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/onboarding/status', [OnboardingController::class, 'status']);
        Route::get('/account/photo', [\App\Http\Controllers\Api\AccountPhotoController::class, 'handle']);
        Route::post('/account/photo', [\App\Http\Controllers\Api\AccountPhotoController::class, 'handle'])->middleware('throttle:school-uploads');
        Route::get('/contact-options', ContactOptionsController::class);
        Route::put('/onboarding/institution', [OnboardingController::class, 'institution']);
        Route::post('/onboarding/logo', [OnboardingController::class, 'uploadLogo'])->middleware('throttle:school-uploads');
        Route::post('/account/password', [AccountController::class, 'changePassword']);

        // Onboarding also receives changes from other sessions.
        Route::post('/broadcasting/auth', fn (Request $request) => Broadcast::auth($request));

        // MFA TOTP (segundo factor) del usuario del colegio.
        Route::post('/mfa/setup', [MfaController::class, 'setup'])->middleware('throttle:mfa');
        Route::post('/mfa/confirm', [MfaController::class, 'confirm'])->middleware('throttle:mfa');
        Route::post('/mfa/disable', [MfaController::class, 'disable'])->middleware('throttle:mfa');

        Route::middleware(EnsureOnboardingComplete::class)->group(function () {

            // Ajustes de cuenta del usuario autenticado (perfil, email, clave,
            // desactivacion y vinculacion de Google).
            Route::get('/account', [AccountController::class, 'index']);
            Route::put('/account/profile', [AccountController::class, 'updateProfile']);
            Route::post('/account/email', [AccountController::class, 'changeEmail']);
            Route::post('/account/deactivate', [AccountController::class, 'deactivate']);
            Route::post('/account/google/connect', [AccountController::class, 'googleConnect']);
            Route::delete('/account/google', [AccountController::class, 'googleUnlink']);

            // RBAC: solo quien tenga el permiso 'usuarios.ajustar_permisos' (el rector).
            Route::middleware('can:usuarios.ajustar_permisos')->group(function () {
                Route::get('/rbac/roles', [RoleController::class, 'index']);
                Route::put('/rbac/roles/{role}/permissions/{permission}', [RoleController::class, 'togglePermission']);
                Route::post('/rbac/roles', [RoleController::class, 'storeCustomRole']);
                Route::put('/rbac/roles/{role}', [RoleController::class, 'updateCustomRole']);
                Route::delete('/rbac/roles/{role}', [RoleController::class, 'destroyCustomRole']);
                Route::put('/rbac/usuarios/{usuario}/roles-adicionales', [RoleController::class, 'assignCustomRoles']);
            });

            // Usuarios del colegio (permiso 'usuarios.gestionar'): el alta/edicion
            // puede apuntar a una sede (tenant hijo) y se escribe en su propia BD.
            Route::middleware('can:usuarios.gestionar')->prefix('usuarios')->group(function () {
                Route::get('/', [UserController::class, 'index']);
                Route::post('/', [UserController::class, 'store']);
                Route::put('/{id}', [UserController::class, 'update']);
                Route::delete('/{id}', [UserController::class, 'destroy']);
                Route::get('/{id}/temporal-password', [UserController::class, 'temporalPassword']);
                Route::post('/{id}/reset-password', [UserController::class, 'resetPassword']);
            });

            /*
             | Académico — Bloque A (Fase 1): años lectivos, periodos y configuración
             | del colegio. Se definen en routes/tenant_academico.php (compartidas con
             | el grupo central header-resuelto de la suplantación, en routes/api.php)
             | para que ambos caminos apunten a los MISMOS controladores del colegio.
             | Aquí ya estamos bajo `api` + `auth:sanctum` + tenancy por subdominio.
             */
            require base_path('routes/tenant_academico.php');
        });
    });
});
