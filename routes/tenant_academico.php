<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Academico\AcademicOptionsController;
use App\Http\Controllers\Api\Academico\AnoLectivoController;
use App\Http\Controllers\Api\Academico\AsistenciaController;
use App\Http\Controllers\Api\Academico\AsistenciaCorreccionController;
use App\Http\Controllers\Api\Academico\AulaArchivoController;
use App\Http\Controllers\Api\Academico\AulaController;
use App\Http\Controllers\Api\Academico\AulaCuestionarioController;
use App\Http\Controllers\Api\Academico\AulaMedioController;
use App\Http\Controllers\Api\Academico\BloqueHorarioController;
use App\Http\Controllers\Api\Academico\BoletinEmisionController;
use App\Http\Controllers\Api\Academico\BoletinObservacionController;
use App\Http\Controllers\Api\Academico\BoletinPlantillaController;
use App\Http\Controllers\Api\Academico\DatosInstitucionalesController;
use App\Http\Controllers\Api\Academico\DirectorGrupoController;
use App\Http\Controllers\Api\Academico\EscalaOpcionController;
use App\Http\Controllers\Api\Academico\EscalaValorativaController;
use App\Http\Controllers\Api\Academico\EspacioFisicoController;
use App\Http\Controllers\Api\Academico\EvaluacionController;
use App\Http\Controllers\Api\Academico\SchoolMailReviewController;
use App\Http\Controllers\Api\Academico\EventoController;
use App\Http\Controllers\Api\Academico\GradoController;
use App\Http\Controllers\Api\Academico\GrupoController;
use App\Http\Controllers\Api\Academico\HorarioController;
use App\Http\Controllers\Api\Academico\IndicadorController;
use App\Http\Controllers\Api\Academico\IndicatorPolicyController;
use App\Http\Controllers\Api\Academico\IndicatorSheetController;
use App\Http\Controllers\Api\Academico\JornadaController;
use App\Http\Controllers\Api\Academico\ManualAnnualResultController;
use App\Http\Controllers\Api\Academico\ManualAreaResultController;
use App\Http\Controllers\Api\Academico\MetodoAprobacionController;
use App\Http\Controllers\Api\Academico\ModeloPedagogicoController;
use App\Http\Controllers\Api\Academico\NivelController;
use App\Http\Controllers\Api\Academico\PeriodoController;
use App\Http\Controllers\Api\Academico\PlanEstudiosController;
use App\Http\Controllers\Api\Academico\PlanillaActividadesController;
use App\Http\Controllers\Api\Academico\PreinformeController;
use App\Http\Controllers\Api\Academico\PreparacionEvaluacionController;
use App\Http\Controllers\Api\Academico\PromocionAcademicaController;
use App\Http\Controllers\Api\Academico\RecuperacionAcademicaController;
use App\Http\Controllers\Api\Academico\SedeController;
use App\Http\Controllers\Api\Academico\SieeController;
use App\Http\Controllers\Api\EnrollmentRosterController;
use App\Http\Controllers\Api\EnrollmentSettingsController;
use App\Http\Controllers\Api\IngresoController;
use App\Http\Controllers\Api\InstitutionContextController;
use App\Http\Controllers\Api\LoginAppearanceController;
use App\Http\Controllers\Api\NotificationRecordController;
use App\Http\Controllers\Api\NotificationUpdateController;
use App\Http\Controllers\Api\Platform\StorageController;
use App\Http\Controllers\Api\SchoolMailController;
use App\Http\Controllers\Api\SubscriptionOffersController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WorkDraftFileController;
use App\Http\Middleware\RequireOpaqueAcademicContract;
use App\Http\Middleware\ResolveAcademicInputIdentifiers;
use App\Http\Middleware\ResolveAcademicRouteIdentifier;
use App\Http\Middleware\ResolveOpaqueSieeYear;
use App\Http\Controllers\Api\DashboardPendingController;
use App\Services\ConfigurationGate;
use Illuminate\Support\Facades\Route;

require __DIR__.'/work_drafts.php';
Route::get('/school-branding', [\App\Http\Controllers\Api\OnboardingController::class, 'status']);
Route::post('/school-branding/logo', [\App\Http\Controllers\Api\OnboardingController::class, 'uploadLogo'])->middleware('throttle:school-uploads');
Route::get('/school-branding/logo', [\App\Http\Controllers\Api\OnboardingController::class, 'logo']);
Route::get('/subscription', [\App\Http\Controllers\Api\SubscriptionOffersController::class, 'current']);
Route::prefix('school-rbac')->middleware(RequireOpaqueAcademicContract::class)->group(base_path('routes/school_rbac.php'));
Route::get('/login-appearance', [LoginAppearanceController::class, 'show']);
Route::get('/login-appearance/image', [LoginAppearanceController::class, 'image']);
Route::post('/login-appearance', [LoginAppearanceController::class, 'update'])->middleware('throttle:school-uploads');
Route::delete('/login-appearance', [LoginAppearanceController::class, 'update']);
Route::get('/dashboard/resumen', [\App\Http\Controllers\Api\DashboardController::class, 'school']);
Route::get('/dashboard/pendientes', DashboardPendingController::class);
Route::get('/notification-records', [NotificationRecordController::class, 'index']);
Route::get('/notification-updates', [NotificationUpdateController::class, 'index']);
Route::get('/notification-updates/movimientos/{token}', [NotificationUpdateController::class, 'movement'])->where('token', '[A-Za-z0-9_-]{24}');
Route::post('/work-draft-files/response/{resourceToken}/{token}', [WorkDraftFileController::class, 'storeResponse'])
    ->where(['resourceToken' => '[A-Za-z0-9_-]{24}', 'token' => '[A-Za-z0-9_-]{24}'])->middleware('throttle:30,1');
Route::post('/work-draft-files/{sectionToken}/{token}', [WorkDraftFileController::class, 'store'])
    ->where(['sectionToken' => '[A-Za-z0-9_-]{24}', 'token' => '[A-Za-z0-9_-]{24}'])->middleware('throttle:30,1');
Route::get('/work-draft-files/{token}', [WorkDraftFileController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]{24}')->middleware('throttle:60,1');

/*
|--------------------------------------------------------------------------
| Rutas ACADEMICAS del colegio (Bloque A / Fase 1) — COMPARTIDAS
|--------------------------------------------------------------------------
|
| Estas definiciones se incluyen (require) desde DOS lugares para que apunten
| a los MISMOS controladores del colegio:
|
|   1. routes/tenant.php  -> grupo de SUBDOMINIO (<slug>.<dominio>), como
|      siempre lo han consumido los colegios reales.
|   2. routes/api.php     -> grupo CENTRAL con sesión de suplantación en cookie
|      HttpOnly, por donde el superadmin alcanza el colegio sin subdominio.
|
| Se asume que el grupo incluyente YA aplica:
|   - `auth:sanctum` (identidad del usuario del colegio o del usuario sombra),
|   - el prefijo `api`,
|   - y la inicialización de tenancy (por subdominio o sesión de suplantación).
| Aqui solo van los controles de autorizacion por permiso (`can:`).
|
*/

Route::middleware(RequireOpaqueAcademicContract::class)->group(function () {
    Route::get('/desarrollo/revision',
        fn () => \App\Support\Realtime\RealtimeChanges::developmentRevision((string) tenant()->getKey()));
    Route::get('/director-grupo/mis-grupos', [DirectorGrupoController::class, 'mine']);
    Route::get('/indicadores/bases', [IndicadorController::class, 'bases']);
    Route::get('/indicadores/tabla', [IndicatorSheetController::class, 'index']);
    Route::put('/indicadores/tabla/{subjectToken}', [IndicatorSheetController::class, 'save']);
    Route::delete('/indicadores/tabla/{subjectToken}', [IndicatorSheetController::class, 'delete']);
    Route::get('/indicadores/politica/{yearToken}', [IndicatorPolicyController::class, 'show']);
    Route::put('/indicadores/politica/{yearToken}', [IndicatorPolicyController::class, 'update']);
    Route::get('/indicadores/borradores', [IndicadorController::class, 'borradores']);
    Route::get('/indicadores/opciones-asignadas', [IndicadorController::class, 'opcionesAsignadas']);
    Route::get('/indicadores/contexto/{yearToken}', [IndicadorController::class, 'contexto']);
    Route::get('/indicadores/vinculos', [IndicadorController::class, 'vinculos']);
    Route::get('/indicadores', [IndicadorController::class, 'index']);
    Route::post('/indicadores', [IndicadorController::class, 'crear']);
    Route::post('/indicadores/grupo', [IndicadorController::class, 'crearGrupo']);
    Route::put('/indicadores/{indicatorToken}', [IndicadorController::class, 'revisar']);
    Route::post('/indicadores/{indicatorToken}/vinculos', [IndicadorController::class, 'vincular']);
    Route::put('/indicadores/vinculos/{bindingToken}', [IndicadorController::class, 'actualizarVinculo']);
    Route::put('/indicadores/vinculos/{bindingToken}/texto', [IndicadorController::class, 'editarTextoGrado']);
    Route::put('/indicadores/vinculos/{bindingToken}/variante', [IndicadorController::class, 'variante']);
    Route::get('/boletines/politica', [BoletinObservacionController::class, 'politica']);
    Route::put('/boletines/politica', [BoletinObservacionController::class, 'guardarPolitica']);
    Route::get('/boletines/observaciones/grupo', [BoletinObservacionController::class, 'group']);
    Route::get('/boletines/observaciones/{matriculaToken}', [BoletinObservacionController::class, 'index']);
    Route::put('/boletines/observaciones/{matriculaToken}', [BoletinObservacionController::class, 'guardar']);
    Route::post('/boletines/observaciones/{matriculaToken}/aprobar', [BoletinObservacionController::class, 'aprobar']);
    Route::get('/boletines/predefinidos', [BoletinPlantillaController::class, 'presets']);
    Route::post('/boletines/predefinidos/{key}', [BoletinPlantillaController::class, 'usePreset']);
    Route::get('/boletines/plantillas', [BoletinPlantillaController::class, 'index']);
    Route::post('/boletines/plantillas', [BoletinPlantillaController::class, 'create']);
    Route::post('/boletines/plantillas/archivos', [BoletinPlantillaController::class, 'uploadAsset']);
    Route::get('/boletines/plantillas/archivos/{token}', [BoletinPlantillaController::class, 'asset']);
    Route::get('/boletines/plantillas/{token}/revisiones', [BoletinPlantillaController::class, 'revisions']);
    Route::get('/boletines/plantillas/{token}', [BoletinPlantillaController::class, 'show']);
    Route::put('/boletines/plantillas/{token}', [BoletinPlantillaController::class, 'save']);
    Route::delete('/boletines/plantillas/{token}', [BoletinPlantillaController::class, 'destroy']);
    Route::post('/boletines/plantillas/{token}/publicar', [BoletinPlantillaController::class, 'publish']);
    Route::get('/boletines/emisiones/{matriculaToken}', [BoletinEmisionController::class, 'index']);
    Route::get('/boletines/emisiones/{matriculaToken}/preparacion', [BoletinEmisionController::class, 'preview']);
    Route::post('/boletines/emisiones/{matriculaToken}/preparar', [BoletinEmisionController::class, 'prepare']);
    Route::post('/boletines/emisiones/{matriculaToken}/emitir', [BoletinEmisionController::class, 'emit']);
    Route::post('/boletines/emisiones/documentos/{issueToken}/aprobar', [BoletinEmisionController::class, 'approve']);
    Route::post('/boletines/emisiones/documentos/{issueToken}/publicar', [BoletinEmisionController::class, 'publish']);
    Route::get('/boletines/emisiones/documentos/{issueToken}/pdf', [BoletinEmisionController::class, 'pdf']);
    Route::get('/catalogos-academicos', AcademicOptionsController::class);
    Route::get('/config/escalas/{escala}/opciones/{opcion}/imagen', [EscalaOpcionController::class, 'image'])->middleware([
        ResolveAcademicRouteIdentifier::class.':escala,escala-valorativa',
        ResolveAcademicRouteIdentifier::class.':opcion,escala-opcion',
    ]);
    Route::get('/preinformes', [PreinformeController::class, 'index']);
    Route::put('/preinformes/{periodo}', [PreinformeController::class, 'save']);
    Route::put('/evaluacion/planillas/{asignacion}/{periodo}/actividades', [PlanillaActividadesController::class, 'save'])->middleware([
        ResolveAcademicRouteIdentifier::class.':asignacion,asignacion-docente',
        ResolveAcademicRouteIdentifier::class.':periodo,periodo',
    ]);
    Route::prefix('aula/recursos/{publicacion}/revision-correos')->middleware('can:aula.correos.revisar')->group(function () {
        Route::get('/', [SchoolMailReviewController::class, 'index'])->defaults('modulo', 'aula');
        Route::post('/{selector}', [SchoolMailReviewController::class, 'decide'])->defaults('modulo', 'aula');
    });
    Route::prefix('aula')->controller(AulaController::class)->group(function () {
        Route::get('/catalogo', 'catalogo');
        Route::get('/historial/entregas', 'historialEntregas');
        Route::get('/configuracion', 'configuracion')->middleware('can:aula.configurar');
        Route::put('/configuracion', 'guardarConfiguracion')->middleware('can:aula.configurar');
        Route::get('/{aulaToken}', 'ver');
        Route::post('/{aulaToken}/secciones', 'crearSeccion');
        Route::get('/secciones/{sectionToken}/planilla', 'planillaDestino');
        Route::put('/secciones/{token}', 'editarSeccion');
        Route::delete('/secciones/{token}', 'eliminarSeccion');
        Route::post('/secciones/{token}/restaurar', 'restaurarSeccion');
        Route::post('/secciones/{sectionToken}/recursos', 'crearRecurso');
        Route::get('/recursos/{token}', 'verRecurso');
        Route::post('/recursos/{token}/abrir', 'abrirRecurso');
        Route::put('/recursos/{token}', 'editarRecurso');
        Route::post('/recursos/{token}/vincular-planilla', 'vincularPlanilla');
        Route::post('/recursos/{token}/archivar', 'archivarRecurso');
        Route::delete('/recursos/{token}', 'eliminarRecurso');
        Route::post('/recursos/{token}/restaurar', 'restaurarRecurso');
        Route::post('/recursos/{token}/entregas', 'entregar');
        Route::post('/recursos/{token}/entregas/borrador', 'borradorEntrega');
        Route::get('/recursos/{resourceToken}/entregas', 'entregas');
        Route::put('/entregas/{token}/calificar', 'calificar');
        Route::put('/entregas/{token}/revisar', 'revisarEntrega');
    });
    Route::prefix('aula')->controller(AulaCuestionarioController::class)->group(function () {
        Route::put('/recursos/{token}/preguntas', 'guardarPreguntas');
        Route::get('/recursos/{token}/mi-intento', 'miIntento');
        Route::post('/recursos/{token}/intentos', 'iniciar');
        Route::get('/recursos/{resourceToken}/intentos', 'intentos');
        Route::get('/intentos/{token}', 'verIntento');
        Route::put('/intentos/{token}/respuestas', 'guardarRespuestas');
        Route::put('/intentos/{token}/pagina', 'cambiarPagina');
        Route::post('/intentos/{token}/finalizar', 'finalizar');
        Route::post('/intentos/{token}/reintentar-planilla', 'reintentarPlanilla');
        Route::post('/intentos/{token}/incidentes', 'incidente');
        Route::post('/intentos/{token}/reactivar', 'reactivar');
        Route::put('/intentos/{token}/calificar', 'calificar');
        Route::put('/intentos/{token}/revisar-preguntas', 'revisarPreguntas');
    });
    Route::prefix('aula')->controller(AulaMedioController::class)->group(function () {
        Route::post('/preguntas/{token}/medios', 'subirPregunta')->middleware('throttle:school-uploads');
        Route::delete('/preguntas/medios/{token}', 'quitarPregunta');
        Route::get('/preguntas/medios/{token}', 'verPregunta');
        Route::post('/intentos/{attemptToken}/preguntas/{questionToken}/respuesta-medio', 'subirRespuesta')
            ->middleware('throttle:school-uploads');
        Route::get('/respuestas/medios/{token}', 'verRespuesta');
    });
    Route::prefix('aula')->controller(AulaArchivoController::class)->group(function () {
        Route::post('/{token}/portada', 'subirPortada')->middleware('throttle:school-uploads');
        Route::get('/{token}/portada', 'descargarPortada');
        Route::post('/recursos/{token}/adjuntos', 'subirRecurso')->middleware('throttle:school-uploads');
        Route::post('/entregas/{token}/adjuntos', 'subirEntrega')->middleware('throttle:school-uploads');
        Route::get('/adjuntos/{token}/imagen', 'verImagen');
        Route::get('/adjuntos/{token}/medio', 'verMedio');
        Route::get('/adjuntos/{token}/vista-oficina', 'verOficina');
        Route::delete('/adjuntos/{token}', 'quitarAdjunto');
        Route::get('/adjuntos/{token}', 'descargar');
    });

    // Años lectivos y periodos: permiso 'academico.anos.gestionar'.
    Route::middleware('can:academico.anos.gestionar')->group(function () {
        Route::get('/anos-lectivos', [AnoLectivoController::class, 'index']);
        Route::put('/anos-lectivos/{id}/acceso-estudiantil', [AnoLectivoController::class, 'accesoEstudiantil'])
            ->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::post('/anos-lectivos', [AnoLectivoController::class, 'store']);
        Route::post('/anos-lectivos/{id}/duplicar', [AnoLectivoController::class, 'duplicar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::post('/anos-lectivos/{id}/copiar-configuracion', [AnoLectivoController::class, 'copiarConfiguracion'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::get('/anos-lectivos/{id}/estado-copia', [AnoLectivoController::class, 'estadoCopia'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::get('/anos-lectivos/{id}/resumen-duplicacion', [AnoLectivoController::class, 'resumenDuplicacion'])
            ->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::get('/anos-lectivos/{id}', [AnoLectivoController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::put('/anos-lectivos/{id}', [AnoLectivoController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::delete('/anos-lectivos/{id}', [AnoLectivoController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');

        // Periodos: index/store anidados bajo el año; mutaciones por id de periodo.
        Route::get('/anos-lectivos/{ano}/periodos', [PeriodoController::class, 'index'])->middleware(ResolveAcademicRouteIdentifier::class.':ano,ano-lectivo');
        Route::post('/anos-lectivos/{ano}/periodos', [PeriodoController::class, 'store'])->middleware(ResolveAcademicRouteIdentifier::class.':ano,ano-lectivo');
        Route::put('/periodos/{id}', [PeriodoController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,periodo');
        Route::delete('/periodos/{id}', [PeriodoController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,periodo');
    });

    // La gestión del calendario puede delegarse; sus cambios de estado son del rector.
    Route::middleware('can:academico.anos.transicionar')->group(function () {
        Route::get('/anos-lectivos/{ano}/promociones', [PromocionAcademicaController::class, 'index'])->middleware(ResolveAcademicRouteIdentifier::class.':ano,ano-lectivo');
        Route::put('/anos-lectivos/{ano}/promociones/politica', [PromocionAcademicaController::class, 'policy'])->middleware(ResolveAcademicRouteIdentifier::class.':ano,ano-lectivo');
        Route::put('/anos-lectivos/{ano}/promociones/{matricula}', [PromocionAcademicaController::class, 'approve'])->middleware([
            ResolveAcademicRouteIdentifier::class.':ano,ano-lectivo', ResolveAcademicRouteIdentifier::class.':matricula,matricula',
        ]);
        Route::post('/anos-lectivos/{id}/iniciar', [AnoLectivoController::class, 'iniciar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::get('/anos-lectivos/{id}/revision-cierre', [AnoLectivoController::class, 'revisionCierre'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::post('/anos-lectivos/{id}/cerrar', [AnoLectivoController::class, 'cerrar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
        Route::post('/anos-lectivos/{id}/reabrir', [AnoLectivoController::class, 'reabrir'])->middleware(ResolveAcademicRouteIdentifier::class.':id,ano-lectivo');
    });
    Route::middleware('can:academico.periodos.transicionar')->group(function () {
        Route::post('/periodos/{id}/abrir', [PeriodoController::class, 'abrir'])->middleware(ResolveAcademicRouteIdentifier::class.':id,periodo');
        Route::post('/periodos/{id}/cerrar', [PeriodoController::class, 'cerrar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,periodo');
        Route::post('/periodos/{id}/reabrir', [PeriodoController::class, 'reabrir'])->middleware(ResolveAcademicRouteIdentifier::class.':id,periodo');
    });

    // Configuración del colegio: permiso 'academico.configurar'.
    Route::middleware('can:academico.configurar')->prefix('config')->group(function () {
        // Estado del gate de operabilidad (D-CONFIG-MIN): que bloques estan completos.
        Route::get('/progreso', fn () => response()->json(ConfigurationGate::estado()));

        Route::get('/datos-institucionales', [DatosInstitucionalesController::class, 'show']);
        Route::put('/datos-institucionales', [DatosInstitucionalesController::class, 'update']);
        Route::put('/directorio-publico', [DatosInstitucionalesController::class, 'guardarDirectorioPublico']);
        Route::get('/zona-horaria', [DatosInstitucionalesController::class, 'zonaHoraria']);
        Route::put('/zona-horaria', [DatosInstitucionalesController::class, 'guardarZonaHoraria']);

        Route::get('/escalas', [EscalaValorativaController::class, 'index']);
        Route::post('/escalas', [EscalaValorativaController::class, 'store']);
        Route::put('/escalas/{id}', [EscalaValorativaController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,escala-valorativa');
        Route::delete('/escalas/{id}', [EscalaValorativaController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,escala-valorativa');
        Route::put('/escalas/{escala}/opciones', [EscalaOpcionController::class, 'save'])->middleware(ResolveAcademicRouteIdentifier::class.':escala,escala-valorativa');
        Route::post('/escalas/{escala}/opciones/{opcion}/imagen', [EscalaOpcionController::class, 'upload'])->middleware([
            ResolveAcademicRouteIdentifier::class.':escala,escala-valorativa',
            ResolveAcademicRouteIdentifier::class.':opcion,escala-opcion', 'throttle:school-uploads',
        ]);

        Route::get('/metodos-aprobacion', [MetodoAprobacionController::class, 'index']);
        Route::post('/metodos-aprobacion', [MetodoAprobacionController::class, 'store']);
        Route::put('/metodos-aprobacion/{id}', [MetodoAprobacionController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,metodo-aprobacion');
        Route::delete('/metodos-aprobacion/{id}', [MetodoAprobacionController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,metodo-aprobacion');

        Route::get('/modelos-pedagogicos', [ModeloPedagogicoController::class, 'index']);
        Route::post('/modelos-pedagogicos', [ModeloPedagogicoController::class, 'store']);
        Route::put('/modelos-pedagogicos/{id}', [ModeloPedagogicoController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,modelo-pedagogico');
        Route::delete('/modelos-pedagogicos/{id}', [ModeloPedagogicoController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,modelo-pedagogico');
    });

    // Jerarquía organizacional (Bloque B / Fase 1): Sede→Jornada→Nivel→Grado→
    // Grupo + bloques horarios + espacios físicos. Permiso 'academico.estructura.gestionar'.
    Route::middleware(['can:academico.estructura.gestionar', ResolveAcademicInputIdentifiers::class])->prefix('estructura')->group(function () {
        // Sedes
        Route::get('/sedes', [SedeController::class, 'index']);
        Route::post('/sedes', [SedeController::class, 'store']);
        Route::get('/sedes/opciones', [SedeController::class, 'options']);
        Route::get('/sedes/{id}', [SedeController::class, 'show']);
        Route::put('/sedes/{id}', [SedeController::class, 'update']);
        Route::delete('/sedes/{id}', [SedeController::class, 'destroy']);
        Route::post('/sedes/{id}/heredar', [SedeController::class, 'heredar']);

        // Jornadas (pertenecen a una sede)
        Route::get('/jornadas', [JornadaController::class, 'index']);
        Route::post('/jornadas', [JornadaController::class, 'store']);
        Route::get('/jornadas/{id}', [JornadaController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,jornada');
        Route::put('/jornadas/{id}', [JornadaController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,jornada');
        Route::delete('/jornadas/{id}', [JornadaController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,jornada');

        // Niveles educativos
        Route::get('/niveles', [NivelController::class, 'index']);
        Route::post('/niveles', [NivelController::class, 'store']);
        Route::get('/niveles/{id}', [NivelController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,nivel');
        Route::put('/niveles/{id}', [NivelController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,nivel');
        Route::delete('/niveles/{id}', [NivelController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,nivel');

        // Grados (pertenecen a un nivel)
        Route::get('/grados', [GradoController::class, 'index']);
        Route::post('/grados', [GradoController::class, 'store']);
        Route::get('/grados/{id}', [GradoController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grado');
        Route::put('/grados/{id}', [GradoController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grado');
        Route::delete('/grados/{id}', [GradoController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grado');

        // Grupos (grado + año lectivo + jornada)
        Route::get('/grupos', [GrupoController::class, 'index']);
        Route::post('/grupos', [GrupoController::class, 'store']);
        Route::get('/grupos/{id}', [GrupoController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grupo');
        Route::put('/grupos/{id}', [GrupoController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grupo');
        Route::delete('/grupos/{id}', [GrupoController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grupo');
        Route::get('/grupos/{id}/director', [DirectorGrupoController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grupo');
        Route::put('/grupos/{id}/director', [DirectorGrupoController::class, 'save'])->middleware(ResolveAcademicRouteIdentifier::class.':id,grupo');

        // Bloques horarios
        Route::get('/bloques-horarios', [BloqueHorarioController::class, 'index']);
        Route::post('/bloques-horarios', [BloqueHorarioController::class, 'store']);
        Route::get('/bloques-horarios/{id}', [BloqueHorarioController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,bloque-horario');
        Route::put('/bloques-horarios/{id}', [BloqueHorarioController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,bloque-horario');
        Route::delete('/bloques-horarios/{id}', [BloqueHorarioController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,bloque-horario');

        // Espacios físicos
        Route::get('/espacios-fisicos', [EspacioFisicoController::class, 'index']);
        Route::post('/espacios-fisicos', [EspacioFisicoController::class, 'store']);
        Route::get('/espacios-fisicos/{id}', [EspacioFisicoController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,espacio-fisico');
        Route::put('/espacios-fisicos/{id}', [EspacioFisicoController::class, 'update'])->middleware(ResolveAcademicRouteIdentifier::class.':id,espacio-fisico');
        Route::delete('/espacios-fisicos/{id}', [EspacioFisicoController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,espacio-fisico');
    });

    // Plan de estudios (Bloque C): áreas y materias. Las asignaciones y horarios
    // se suman sobre estas entidades en el siguiente incremento.
    Route::middleware(['can:academico.plan_estudios.gestionar', ResolveAcademicInputIdentifiers::class])->prefix('plan-estudios')->group(function () {
        Route::get('/areas', [PlanEstudiosController::class, 'areas']);
        Route::post('/areas', [PlanEstudiosController::class, 'storeArea']);
        Route::put('/areas/{id}', [PlanEstudiosController::class, 'updateArea'])->middleware(ResolveAcademicRouteIdentifier::class.':id,area');
        Route::delete('/areas/{id}', [PlanEstudiosController::class, 'destroyArea'])->middleware(ResolveAcademicRouteIdentifier::class.':id,area');

        Route::get('/materias', [PlanEstudiosController::class, 'materias']);
        Route::post('/materias', [PlanEstudiosController::class, 'storeMateria']);
        Route::put('/materias/{id}', [PlanEstudiosController::class, 'updateMateria'])->middleware(ResolveAcademicRouteIdentifier::class.':id,materia');
        Route::delete('/materias/{id}', [PlanEstudiosController::class, 'destroyMateria'])->middleware(ResolveAcademicRouteIdentifier::class.':id,materia');
    });

    // Carga genérica institucional: requiere permiso y límite por usuario/colegio.
    // Los adjuntos de un módulo usan su propia autorización de recurso.
    Route::post('/archivos', [StorageController::class, 'store'])
        ->middleware(['can:archivos.subir', 'throttle:school-uploads']);

    Route::get('/horarios', [HorarioController::class, 'index'])->middleware(ResolveAcademicInputIdentifiers::class);
    Route::get('/asistencias', [AsistenciaController::class, 'index']);
    Route::get('/asistencias/tendencia', [AsistenciaController::class, 'tendencia']);
    Route::get('/asistencias/planilla', [AsistenciaController::class, 'sheet']);
    Route::put('/asistencias', [AsistenciaController::class, 'save']);
    Route::get('/asistencias/politica/{ano}', [AsistenciaController::class, 'policy'])
        ->middleware(ResolveAcademicRouteIdentifier::class.':ano,ano-lectivo');
    Route::put('/asistencias/politica/{ano}', [AsistenciaController::class, 'savePolicy'])
        ->middleware(ResolveAcademicRouteIdentifier::class.':ano,ano-lectivo');
    Route::get('/asistencias/mis-faltas', [AsistenciaCorreccionController::class, 'ownAbsences']);
    Route::get('/asistencias/solicitudes', [AsistenciaCorreccionController::class, 'index']);
    Route::post('/asistencias/solicitudes', [AsistenciaCorreccionController::class, 'store']);
    Route::put('/asistencias/solicitudes/{token}/revision-docente', [AsistenciaCorreccionController::class, 'review']);
    Route::put('/asistencias/solicitudes/{token}/resolucion', [AsistenciaCorreccionController::class, 'resolve']);
    Route::middleware(ResolveAcademicInputIdentifiers::class)->prefix('evaluacion')->controller(EvaluacionController::class)->group(function () {
        Route::get('/catalogo', 'catalogo');
        Route::get('/planillas/{asignacion}/{periodo}', 'planilla')->middleware([
            ResolveAcademicRouteIdentifier::class.':asignacion,asignacion-docente',
            ResolveAcademicRouteIdentifier::class.':periodo,periodo',
        ]);
        Route::put('/planillas/{asignacion}/{periodo}', 'notas')->middleware([
            ResolveAcademicRouteIdentifier::class.':asignacion,asignacion-docente',
            ResolveAcademicRouteIdentifier::class.':periodo,periodo',
        ]);
        Route::post('/planillas/{asignacion}/{periodo}/vista-previa', 'preview')->middleware([
            ResolveAcademicRouteIdentifier::class.':asignacion,asignacion-docente',
            ResolveAcademicRouteIdentifier::class.':periodo,periodo',
            'throttle:120,1',
        ]);
        Route::put('/planillas/{asignacion}/{periodo}/resultados-manuales/{matricula}', 'resultadoManual')->middleware([
            ResolveAcademicRouteIdentifier::class.':asignacion,asignacion-docente',
            ResolveAcademicRouteIdentifier::class.':periodo,periodo',
            ResolveAcademicRouteIdentifier::class.':matricula,matricula',
        ]);
        Route::put('/planillas/{asignacion}/{periodo}/componentes/{componente}/resultados-manuales/{matricula}', 'resultadoManualComponente')->middleware([
            ResolveAcademicRouteIdentifier::class.':asignacion,asignacion-docente',
            ResolveAcademicRouteIdentifier::class.':periodo,periodo',
            ResolveAcademicRouteIdentifier::class.':componente,componente-evaluacion',
            ResolveAcademicRouteIdentifier::class.':matricula,matricula',
        ]);
        Route::post('/componentes', 'componente');
        Route::put('/componentes/{id}', 'componente')->middleware(ResolveAcademicRouteIdentifier::class.':id,componente-evaluacion');
        Route::post('/actividades', 'actividad');
        Route::put('/actividades/{id}', 'actividad')->middleware(ResolveAcademicRouteIdentifier::class.':id,actividad-evaluacion');
        Route::get('/boletines/{id}', 'boletin')->middleware(ResolveAcademicRouteIdentifier::class.':id,matricula');
    });
    Route::middleware([ResolveAcademicInputIdentifiers::class, 'can:notas.resultados_area.gestionar'])
        ->prefix('evaluacion/areas/manual')->controller(ManualAreaResultController::class)->group(function () {
            Route::get('/', 'index');
            Route::put('/{grupo}/{periodo}/{area}/{matricula}', 'update')->middleware([
                ResolveAcademicRouteIdentifier::class.':grupo,grupo',
                ResolveAcademicRouteIdentifier::class.':periodo,periodo',
                ResolveAcademicRouteIdentifier::class.':area,area',
                ResolveAcademicRouteIdentifier::class.':matricula,matricula',
            ]);
        });
    Route::middleware([ResolveAcademicInputIdentifiers::class, 'can:notas.resultados_anuales.gestionar'])
        ->prefix('evaluacion/anuales/manual')->controller(ManualAnnualResultController::class)->group(function () {
            Route::get('/', 'index');
            Route::put('/{grupo}/{matricula}', 'update')->middleware([
                ResolveAcademicRouteIdentifier::class.':grupo,grupo',
                ResolveAcademicRouteIdentifier::class.':matricula,matricula',
            ]);
        });
    Route::middleware(ResolveAcademicInputIdentifiers::class)->prefix('evaluacion/recuperaciones')
        ->controller(RecuperacionAcademicaController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::put('/{id}', 'update')->middleware(ResolveAcademicRouteIdentifier::class.':id,recuperacion-academica');
            Route::post('/{id}/anular', 'anular')->middleware(ResolveAcademicRouteIdentifier::class.':id,recuperacion-academica');
        });
    Route::middleware(['can:academico.configurar', ResolveOpaqueSieeYear::class])->group(function () {
        Route::get('/siee/{id}', [SieeController::class, 'show']);
        Route::get('/siee/{id}/curriculo', [SieeController::class, 'curriculoIndex']);
        Route::put('/siee/{id}', [SieeController::class, 'update']);
        Route::put('/siee/{id}/curriculo', [SieeController::class, 'curriculo']);
        Route::put('/siee/{id}/curriculo/masivo', [SieeController::class, 'curriculoMasivo']);
        Route::get('/siee/{id}/preparacion', [PreparacionEvaluacionController::class, 'show']);
        Route::put('/siee/{id}/preparacion', [PreparacionEvaluacionController::class, 'save']);
        Route::post('/siee/{id}/preparacion/aplicar', [PreparacionEvaluacionController::class, 'apply']);
    });
    Route::middleware(ResolveAcademicInputIdentifiers::class)->group(function () {
        Route::prefix('eventos/{publicacion}/revision-correos')->middleware('can:eventos.correos.revisar')->group(function () {
            Route::get('/', [SchoolMailReviewController::class, 'index'])->defaults('modulo', 'eventos');
            Route::post('/{selector}', [SchoolMailReviewController::class, 'decide'])->defaults('modulo', 'eventos');
        });
        Route::get('/eventos/catalogo', [EventoController::class, 'catalogo']);
        Route::get('/eventos/proximos', [EventoController::class, 'proximos']);
        Route::get('/eventos/avisos-institucionales', [EventoController::class, 'avisosInstitucionales'])
            ->middleware('can:portal.acceder');
        Route::get('/eventos/resumen', [EventoController::class, 'resumen']);
        Route::get('/eventos/flujo', [EventoController::class, 'flujo']);
        Route::get('/eventos/tareas', [EventoController::class, 'tareas']);
        Route::put('/eventos/configuracion', [EventoController::class, 'configurar']);
        Route::get('/eventos', [EventoController::class, 'index']);
        Route::post('/eventos', [EventoController::class, 'guardar']);
        Route::post('/eventos/{id}/publicar', [EventoController::class, 'publicar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,evento');
        Route::post('/eventos/{id}/correos/reintentar', [EventoController::class, 'reintentarCorreos'])->middleware(ResolveAcademicRouteIdentifier::class.':id,evento');
        Route::get('/eventos/{id}', [EventoController::class, 'show'])->middleware(ResolveAcademicRouteIdentifier::class.':id,evento');
        Route::put('/eventos/{id}', [EventoController::class, 'guardar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,evento');
        Route::delete('/eventos/{id}', [EventoController::class, 'destroy'])->middleware(ResolveAcademicRouteIdentifier::class.':id,evento');
        Route::post('/eventos/{id}/archivos', [EventoController::class, 'archivo'])->middleware([
            ResolveAcademicRouteIdentifier::class.':id,evento', 'throttle:school-uploads',
        ]);
    });
    Route::middleware(['can:academico.plan_estudios.gestionar', ResolveAcademicInputIdentifiers::class])->group(function () {
        Route::post('/asignaciones', [HorarioController::class, 'asignar']);
        Route::post('/asignaciones/grupo', [HorarioController::class, 'asignarGrupo']);
        Route::put('/asignaciones/{id}', [HorarioController::class, 'editarAsignacion'])->middleware(ResolveAcademicRouteIdentifier::class.':id,asignacion-docente');
        Route::delete('/asignaciones/{id}', [HorarioController::class, 'desasignar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,asignacion-docente');
        Route::post('/horarios', [HorarioController::class, 'guardar']);
        Route::put('/horarios/{id}', [HorarioController::class, 'guardar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,sesion-horario');
        Route::delete('/horarios/{id}', [HorarioController::class, 'eliminar'])->middleware(ResolveAcademicRouteIdentifier::class.':id,sesion-horario');
    });
});

// Usuarios del colegio (permiso 'usuarios.gestionar'): el alta/edicion
// puede apuntar a una sede (tenant hijo) y se escribe en su propia BD.
// Disponible tanto por subdominio como por header X-Tenant (suplantacion).
Route::middleware('can:usuarios.gestionar')->prefix('usuarios')->group(function () {
    Route::get('/', [UserController::class, 'index']);
    Route::post('/', [UserController::class, 'store']);
    Route::put('/{id}', [UserController::class, 'update']);
    Route::delete('/{id}', [UserController::class, 'destroy']);
    Route::get('/{id}/temporal-password', [UserController::class, 'temporalPassword']);
    Route::post('/{id}/reset-password', [UserController::class, 'resetPassword']);
});

Route::post('/usuarios/{id}/egreso', [UserController::class, 'egresar'])
    ->middleware('can:estudiantes.egreso.gestionar');
Route::get('/usuarios/egreso-candidatos', [UserController::class, 'egresoCandidates'])
    ->middleware('can:estudiantes.egreso.gestionar');

Route::middleware([RequireOpaqueAcademicContract::class, 'can:estudiantes.reincorporacion.autorizar'])->group(function () {
    Route::get('/usuarios/reincorporacion-candidatos', [UserController::class, 'reincorporacionCandidates']);
    Route::post('/usuarios/{token}/reincorporacion', [UserController::class, 'reincorporar'])
        ->where('token', '[A-Za-z0-9_-]{24}');
});

Route::get('/institution-context', InstitutionContextController::class);
Route::get('/subscription/offers', SubscriptionOffersController::class);

Route::prefix('ingreso/configuracion')->middleware(RequireOpaqueAcademicContract::class)->controller(EnrollmentSettingsController::class)->group(function () {
    Route::get('/', 'show');
    Route::put('/', 'save');
});

Route::prefix('matriculas')->middleware(RequireOpaqueAcademicContract::class)->controller(EnrollmentRosterController::class)->group(function () {
    Route::get('/', 'index');
    Route::post('/', 'store');
    Route::get('/geografia', 'geography');
    Route::get('/{token}', 'show');
    Route::post('/{token}/certificados-finales', 'issueFinalGradeCertificate');
    Route::get('/{token}/certificados-finales/{document}/pdf', 'downloadFinalGradeCertificate')->where('document', '[A-Za-z0-9]{24}');
    Route::post('/{token}/constancias-estudio', 'issueStudyCertificate');
    Route::get('/{token}/constancias-estudio/{document}/pdf', 'downloadStudyCertificate')->where('document', '[A-Za-z0-9]{24}');
    Route::post('/{token}/correcciones', 'correctPlacement');
    Route::post('/{token}/promociones-anticipadas', 'recommendPromotion');
    Route::post('/{token}/promociones-anticipadas/{case}/decision', 'decidePromotion');
    Route::post('/{token}/promociones-anticipadas/{case}/constancia', 'issuePromotionCertificate');
    Route::get('/{token}/promociones-anticipadas/{case}/constancia/{format}', 'downloadPromotionCertificate')
        ->whereIn('format', ['pdf', 'pdf-verificable']);
    Route::get('/{token}/promociones-anticipadas/{case}/soportes/{kind}', 'promotionEvidence');
    Route::post('/{token}/soportes', 'addEvidence');
    Route::get('/{token}/soportes/{document}', 'downloadEvidence');
    Route::get('/{token}/consolidaciones', 'consolidations');
    Route::post('/{token}/consolidaciones/{result}/propuesta', 'previewConsolidation');
    Route::post('/{token}/consolidaciones/{result}/apoyos', 'assignSupport');
    Route::post('/{token}/consolidaciones/{result}/aprobar', 'approveConsolidation');
    Route::get('/{token}/valoraciones-ingreso', 'entryAssessments');
    Route::get('/{token}/equivalencias-internas', 'internalEquivalences');
    Route::post('/{token}/equivalencias-internas/{result}', 'approveInternalEquivalence')->where('result', '[A-Za-z0-9]{24}');
    Route::get('/{token}/autorizaciones-cierre', 'closedAuthorizations');
    Route::post('/{token}/autorizaciones-cierre', 'authorizeClosedGrade');
    Route::post('/{token}/autorizaciones-cierre/{grant}/registrar', 'registerClosedGrade')->where('grant', '[A-Za-z0-9]{24}');
    Route::post('/{token}/autorizaciones-cierre/{grant}/revocar', 'revokeClosedAuthorization')->where('grant', '[A-Za-z0-9]{24}');
    Route::get('/{token}/autorizaciones-cierre/soportes/{document}', 'downloadClosedGradeSupport')->where('document', '[A-Za-z0-9_-]{24}');
    Route::post('/{token}/valoraciones-ingreso', 'registerAssessment');
    Route::post('/{token}/valoraciones-ingreso/{result}/aprobar', 'approveAssessment');
    Route::post('/{token}/valoraciones-ingreso/{result}/rectificaciones', 'rectifyAssessment')->where('result', '[A-Za-z0-9]{24}');
    Route::get('/{token}/valoraciones-ingreso/{result}/rectificaciones/{document}', 'downloadAssessmentRectification')->where(['result' => '[A-Za-z0-9]{24}', 'document' => '[A-Za-z0-9_-]{24}']);
    Route::get('/{token}/valoraciones-ingreso/soportes/{document}', 'downloadAssessmentEvidence');
    Route::prefix('/{token}/docencia/{assignment}/definitivas-externas')->group(function () {
        Route::get('/', 'teacherExternalGrades');
        Route::post('/{result}/proponer', 'proposeExternalGrade')->where('result', '[A-Za-z0-9]{24}');
        Route::get('/certificados/{document}', 'downloadTeacherCertificate')->where('document', '[A-Za-z0-9_-]{24}');
    });
    Route::post('/{token}/definitivas-externas/{result}/propuestas/{proposal}', 'reviewTeacherProposal')
        ->where(['result' => '[A-Za-z0-9]{24}', 'proposal' => '[A-Za-z0-9]{24}']);
    Route::get('/{token}/definitivas-externas', 'externalGrades');
    Route::post('/{token}/definitivas-externas/pendientes', 'registerPendingCertificate');
    Route::post('/{token}/definitivas-externas', 'registerExternalGrades');
    Route::post('/{token}/definitivas-externas/{result}/eleccion', 'choosePeriodGrade')->where('result', '[A-Za-z0-9]{24}');
    Route::post('/{token}/definitivas-externas/{result}/rectificaciones', 'rectifyExternalGrade')->where('result', '[A-Za-z0-9]{24}');
    Route::get('/{token}/definitivas-externas/{result}/rectificaciones/{document}', 'downloadExternalRectification')->where(['result' => '[A-Za-z0-9]{24}', 'document' => '[A-Za-z0-9_-]{24}']);
    Route::post('/{token}/definitivas-externas/{result}/aprobar', 'approveExternalGrade');
    Route::post('/{token}/definitivas-externas/{result}/distribucion', 'distributeExternalArea')->where('result', '[A-Za-z0-9]{24}');
    Route::post('/{token}/definitivas-externas/certificados/{document}/sin-equivalencia', 'markWithoutEquivalence');
    Route::get('/{token}/definitivas-externas/certificados/{document}', 'downloadCertificate');
    Route::get('/{token}/notas-de-actividades', 'activityGrades');
    Route::get('/{token}/documentos/{document}', 'download');
});

Route::prefix('mi-renovacion/{renewalToken}')->where(['renewalToken' => '[A-Za-z0-9_-]{24}'])
    ->middleware(RequireOpaqueAcademicContract::class)->controller(\App\Http\Controllers\Api\IngresoPublicController::class)->group(function () {
        Route::get('/solicitud', 'show');
        Route::post('/solicitud/renovacion', 'renewal');
        Route::put('/solicitud/borrador', 'draft');
        Route::post('/solicitud', 'save')->middleware('throttle:ingreso-upload');
        Route::post('/documentos/{requirement}', 'upload')->middleware('throttle:ingreso-upload');
        Route::get('/documentos/{document}', 'download');
        Route::post('/anexos', 'renewalAnnex')->middleware('throttle:ingreso-upload');
    });

Route::prefix('ingreso')->middleware(RequireOpaqueAcademicContract::class)->controller(IngresoController::class)->group(function () {
    Route::get('/resumen', 'summary');
    Route::get('/catalogo', 'catalog');
    Route::get('/mi-estado', 'studentStatus');
    Route::get('/mis-resultados', 'studentResults');
    Route::get('/solicitudes', 'applications');
    Route::get('/notificaciones', 'notifications');
    Route::post('/campanas', 'saveCampaign');
    Route::put('/campanas/{campaign}', 'saveCampaign');
    Route::get('/campanas/{campaign}/solicitudes', 'applications');
    Route::post('/campanas/{campaign}/distribuir', 'distribute');
    Route::prefix('solicitudes/{publicacion}/revision-correos')->middleware('can:ingreso.correos.revisar')->group(function () {
        Route::get('/', [SchoolMailReviewController::class, 'index'])->defaults('modulo', 'ingreso');
        Route::post('/{selector}', [SchoolMailReviewController::class, 'decide'])->defaults('modulo', 'ingreso');
    });
    Route::get('/solicitudes/{application}', 'show');
    Route::post('/solicitudes/{application}/pin', 'activatePin');
    Route::post('/solicitudes/{application}/correcciones', 'correction');
    Route::post('/solicitudes/{application}/validar', 'validateDocuments');
    Route::post('/solicitudes/{application}/decision', 'decide');
    Route::put('/solicitudes/{application}/grado', 'changeGrade');
    Route::put('/solicitudes/{application}/documentos/{document}', 'review');
    Route::get('/solicitudes/{application}/documentos/{document}', 'download');
});

Route::prefix('correo-institucional')->controller(SchoolMailController::class)->group(function () {
    Route::get('/', 'show');
    Route::post('/solicitudes', 'requestChange')->middleware('throttle:school-mail-test');
    Route::put('/', 'save')->middleware('throttle:school-mail-test');
    Route::delete('/', 'disconnect')->middleware('throttle:school-mail-test');
});
