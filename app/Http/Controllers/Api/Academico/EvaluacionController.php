<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Academico;

use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesRequests;
use App\Models\Academico\ActividadEvaluacion;
use App\Models\Academico\AnoLectivo;
use App\Models\Academico\AsignacionDocente;
use App\Models\Academico\Calificacion;
use App\Models\Academico\ComponenteEvaluacion;
use App\Models\Academico\Grupo;
use App\Models\Academico\Materia;
use App\Models\Academico\Matricula;
use App\Models\Academico\Periodo;
use App\Models\Academico\RecuperacionAcademica;
use App\Models\User;
use App\Services\AcademicPlanAccess;
use App\Services\EscalaVisualService;
use App\Services\FlexibleGradingService;
use App\Services\GradebookService;
use App\Services\Ingreso\CertifiedExternalGrades;
use App\Services\RecognizedPeriodGrades;
use App\Services\SieeConfiguration;
use App\Support\Audit\AuditLogger;
use App\Support\EvaluationOpaquePresenter as PublicEval;
use App\Support\OpaqueUrlToken;
use App\Support\StudentRosterName;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class EvaluacionController extends Controller
{
    use PaginatesRequests;

    public function __construct(private GradebookService $book) {}

    public function catalogo(Request $request): JsonResponse
    {
        $user = $request->user();
        $manage = $this->book->manages($user);
        $canEnroll = $this->book->canManageEnrollment($user);
        $view = $request->validate(['vista' => ['sometimes', Rule::in(['planillas', 'matriculas', 'boletines'])]])['vista'] ?? null;
        abort_if($view === 'matriculas' && ! $canEnroll, 403);
        $enrollmentView = $view === 'matriculas';
        $teacher = $user->can('notas.registrar_materia_asignada');
        $reportReader = $user->can('boletines.grupo.ver');
        $indicatorReader = $user->can('indicadores.grupo.ver');
        $indicatorManager = $user->can('indicadores.base.gestionar') || $user->can('indicadores.configurar');
        $directorReader = $reportReader && $view === 'boletines';
        $assignedGroups = fn ($query, string $column) => $query->where(fn ($scope) => $scope
            ->whereIn($column, AsignacionDocente::where('docente_id', $user->id)->select('grupo_id'))
            ->when($directorReader, fn ($scope) => $scope->orWhereIn($column,
                DB::table('directores_grupo')->where('docente_id', $user->id)->select('grupo_id'))));
        $areaManager = $user->can('notas.resultados_area.gestionar');
        $annualManager = $user->can('notas.resultados_anuales.gestionar');
        abort_unless($manage || $teacher || $reportReader || $indicatorReader || $indicatorManager || $user->can('notas.ver_propias')
            || $areaManager || $annualManager || ($enrollmentView && $canEnroll), 403);
        $yearId = $request->filled('ano_lectivo_id') ? $request->integer('ano_lectivo_id') : null;
        $groupId = $request->filled('grupo_id') ? $request->integer('grupo_id') : null;
        $term = trim((string) $request->query('search', ''));
        $assignmentQuery = AsignacionDocente::with(['materia:id,nombre', 'grupo.grado'])
            ->when($enrollmentView || $view === 'boletines', fn ($q) => $q->whereRaw('1 = 0'))
            ->when(! $manage, fn ($q) => $q->where('docente_id', ($teacher || $indicatorReader) ? $user->id : -1))
            ->when($yearId, fn ($q) => $q->where('ano_lectivo_id', $yearId))
            ->when($groupId, fn ($q) => $q->where('grupo_id', $groupId))
            ->when($request->filled('materia_id'), fn ($q) => $q->where('materia_id', $request->integer('materia_id')))
            ->when($request->filled('docente_id'), fn ($q) => $q->where('docente_id', $request->integer('docente_id')))
            ->when($term !== '', fn ($q) => $q->where(fn ($match) => $match
                ->whereHas('materia', fn ($subject) => $subject->where('nombre', 'like', '%'.$term.'%'))
                ->orWhereHas('grupo', fn ($group) => $group->where('nombre', 'like', '%'.$term.'%'))
                ->orWhereHas('docente', fn ($teacherQuery) => $teacherQuery->where('name', 'like', '%'.$term.'%'))));
        $enrollmentQuery = Matricula::with(['estudiante:id,name', 'grupo.grado'])
            ->when($view === 'planillas', fn ($q) => $q->whereRaw('1 = 0'))
            ->when(! $manage && ! ($enrollmentView && $canEnroll), fn ($q) => ($teacher || $reportReader)
                ? $assignedGroups($q, 'grupo_id')
                : $q->conAccesoEstudiantil()->where('estudiante_id', $user->id))
            ->when($yearId, fn ($q) => $q->where('ano_lectivo_id', $yearId))
            ->when($groupId, fn ($q) => $q->where('grupo_id', $groupId))
            ->when($request->filled('estudiante_id'), fn ($q) => $q->where('estudiante_id', $request->integer('estudiante_id')))
            ->when($term !== '', fn ($q) => $q->where(fn ($match) => $match
                ->whereHas('estudiante', fn ($studentQuery) => $studentQuery->where('name', 'like', '%'.$term.'%'))
                ->orWhereHas('grupo', fn ($group) => $group->where('nombre', 'like', '%'.$term.'%'))));
        $availableStatuses = in_array($view, ['matriculas', 'boletines'], true)
            ? (clone $enrollmentQuery)->reorder()->distinct()->pluck('estado')->values() : collect();
        $enrollmentQuery->when($request->filled('estado'), fn ($q) => $q->where('estado', $request->query('estado')));
        $selectedAssignment = $this->selectedByToken($assignmentQuery, 'asignacion-docente', $request->query('asignacion_token'));
        $selectedEnrollment = $this->selectedByToken($enrollmentQuery, 'matricula', $request->query('matricula_token'));
        $assignments = $this->paginateAcademic($assignmentQuery->orderByDesc('id'), $request,
            ['*'], 'asignaciones_page', 'asignaciones_per_page');
        // El grupo cabe completo en la vista; sin grupo se pagina en el servidor.
        // Se ordena por los mismos apellidos que la planilla antes de cortar la página.
        if ($view === 'boletines' && $yearId) {
            $roster = $enrollmentQuery->get()->sort(fn (Matricula $a, Matricula $b) => strcmp(StudentRosterName::sortKey($a->estudiante->name), StudentRosterName::sortKey($b->estudiante->name))
                ?: ($a->id <=> $b->id))->values();
            $pageSize = $groupId ? max(1, $roster->count()) : $this->resolvePerPage($request, 'matriculas_per_page');
            $page = $groupId ? 1 : $this->resolvePage($request, 'matriculas_page');
            $enrollments = new LengthAwarePaginator(
                $roster->forPage($page, $pageSize)->values(), $roster->count(), $pageSize, $page,
                ['pageName' => 'matriculas_page'],
            );
        } else {
            $enrollments = $this->paginateAcademic($enrollmentQuery->orderByDesc('id'), $request,
                ['*'], 'matriculas_page', 'matriculas_per_page');
        }
        $canReadRecoveries = $view === 'boletines' && $user->can('notas.gestionar_nivelaciones');
        $failedEnrollments = $canReadRecoveries
            ? array_fill_keys($this->book->failedEnrollmentIds($enrollments->getCollection()), true) : [];
        $recoveryHistory = $canReadRecoveries ? RecuperacionAcademica::whereIn('matricula_id', $enrollments->getCollection()->pluck('id'))
            ->when(app(\App\Services\AcademicRecoveryService::class)->requiresAssignment($user),
                fn ($q) => $q->whereHas('asignacion', fn ($a) => $a->where('docente_id', $user->id)))
            ->distinct()->pluck('matricula_id')->flip() : collect();
        $availableStudents = $canEnroll && ($enrollmentView || $view === null) ? User::role('estudiante')->where('status', 'active')
            ->when($yearId, fn ($q) => $q->whereNotIn('id', Matricula::where('ano_lectivo_id', $yearId)
                ->where('estado', 'activa')->select('estudiante_id')))
            ->when($request->filled('student_search'), fn ($q) => $q->where('name', 'like', '%'.trim((string) $request->query('student_search')).'%'))
            ->orderBy('name')->limit(50)->get(['id', 'name']) : collect();
        $groupOptions = ($manage || $teacher || $reportReader || $indicatorReader || $areaManager || $annualManager || ($enrollmentView && $canEnroll)) ? $this->boundedCatalog(Grupo::with('grado')->where('estado', 'activo')
            ->when($yearId, fn ($q) => $q->where('ano_lectivo_id', $yearId))
            ->when(! $manage && ! $areaManager && ! $annualManager && ! ($enrollmentView && $canEnroll), fn ($q) => $assignedGroups($q, 'id')),
            $request, 'group_search', [$groupId, $request->integer('selected_grupo_id')]) : collect();
        $subjectOptions = ! $enrollmentView && ($manage || $teacher || $indicatorReader) ? $this->boundedCatalog(Materia::where('estado', 'activo')
            ->when($yearId, fn ($q) => $q->where('ano_lectivo_id', $yearId))
            ->when(! $manage, fn ($q) => $q->whereIn('id', AsignacionDocente::where('docente_id', $user->id)->select('materia_id'))),
            $request, 'materia_search', [$request->integer('materia_id'), $request->integer('selected_materia_id')]) : collect();

        if ($request->boolean('opaque')) {
            abort_if($request->filled('asignacion_token') && ! $selectedAssignment, 404);
            abort_if($request->filled('matricula_token') && ! $selectedEnrollment, 404);

            return response()->json(['data' => [
                'can_manage' => $manage, 'can_manage_enrollments' => $canEnroll, 'can_configure' => $user->can('academico.configurar'),
                'can_view_reports' => $manage || $reportReader || $user->can('notas.ver_propias'),
                'estados_disponibles' => $availableStatuses,
                'can_manage_manual_areas' => $user->can('notas.resultados_area.gestionar'),
                'can_manage_manual_annuals' => $annualManager,
                'anos' => AnoLectivo::orderByDesc('fecha_inicio')->get(['id', 'nombre', 'estado', 'siee'])
                    ->map(fn (AnoLectivo $year) => [...PublicEval::year($year),
                        'area_manual' => (bool) ($year->siee['usar_areas'] ?? false)
                            && ($year->siee['modo_area'] ?? null) === 'MANUAL',
                        'anual_manual' => ($year->siee['modo_anual'] ?? null) === 'MANUAL',
                        'anual_areas' => (bool) ($year->siee['usar_areas'] ?? false)]),
                'periodos' => Periodo::when($yearId, fn ($q) => $q->where('ano_lectivo_id', $yearId))
                    ->orderBy('orden')->get()->map(PublicEval::period(...)),
                'asignaciones' => $assignments->getCollection()->map(PublicEval::assignment(...)),
                'matriculas' => $enrollments->getCollection()->map(fn (Matricula $enrollment) => [
                    ...PublicEval::enrollment($enrollment),
                    'nombre_lista' => StudentRosterName::display($enrollment->estudiante->name),
                    'tiene_resultados_reprobados' => isset($failedEnrollments[$enrollment->id]),
                    'tiene_historial_recuperaciones' => $recoveryHistory->has($enrollment->id),
                ]),
                'pagination' => ['asignaciones' => $this->paginationMeta($assignments), 'matriculas' => $this->paginationMeta($enrollments)],
                'selected_asignacion' => $selectedAssignment ? PublicEval::assignment($selectedAssignment) : null,
                'selected_matricula' => $selectedEnrollment ? PublicEval::enrollment($selectedEnrollment) : null,
                'grupos' => $groupOptions->map(PublicEval::group(...)),
                'materias' => $subjectOptions->map(PublicEval::subject(...)),
                'estudiantes' => $availableStudents->map(PublicEval::user(...)),
                'estudiantes_disponibles' => $availableStudents->map(PublicEval::user(...)),
            ]]);
        }

        return response()->json(['data' => [
            'can_manage' => $manage, 'can_manage_enrollments' => $canEnroll, 'can_configure' => $user->can('academico.configurar'),
            'can_view_reports' => $manage || $reportReader || $user->can('notas.ver_propias'),
            'estados_disponibles' => $availableStatuses,
            'can_manage_manual_areas' => $user->can('notas.resultados_area.gestionar'),
            'can_manage_manual_annuals' => $annualManager,
            'anos' => AnoLectivo::orderByDesc('fecha_inicio')->get(['id', 'nombre', 'estado', 'siee'])
                ->map(fn (AnoLectivo $year) => [...$year->only(['id', 'nombre', 'estado']),
                    'area_manual' => (bool) ($year->siee['usar_areas'] ?? false)
                        && ($year->siee['modo_area'] ?? null) === 'MANUAL',
                    'anual_manual' => ($year->siee['modo_anual'] ?? null) === 'MANUAL',
                    'anual_areas' => (bool) ($year->siee['usar_areas'] ?? false)]),
            'periodos' => Periodo::when($yearId, fn ($q) => $q->where('ano_lectivo_id', $yearId))->orderBy('orden')->get()
                ->map(fn (Periodo $period) => [...$period->toArray(), 'url_token' => OpaqueUrlToken::for('periodo', $period->id)]),
            'asignaciones' => $assignments->getCollection()
                ->map(fn (AsignacionDocente $assignment) => [...$assignment->toArray(), 'url_token' => OpaqueUrlToken::for('asignacion-docente', $assignment->id)]),
            'matriculas' => $enrollments->getCollection()
                ->map(fn (Matricula $enrollment) => [...$enrollment->toArray(), 'url_token' => OpaqueUrlToken::for('matricula', $enrollment->id),
                    'nombre_lista' => StudentRosterName::display($enrollment->estudiante->name),
                    'tiene_resultados_reprobados' => isset($failedEnrollments[$enrollment->id]),
                    'tiene_historial_recuperaciones' => $recoveryHistory->has($enrollment->id)]),
            'pagination' => ['asignaciones' => $this->paginationMeta($assignments), 'matriculas' => $this->paginationMeta($enrollments)],
            'selected_asignacion' => $selectedAssignment ? [...$selectedAssignment->toArray(), 'url_token' => OpaqueUrlToken::for('asignacion-docente', $selectedAssignment->id)] : null,
            'selected_matricula' => $selectedEnrollment ? [...$selectedEnrollment->toArray(), 'url_token' => OpaqueUrlToken::for('matricula', $selectedEnrollment->id)] : null,
            'grupos' => $groupOptions,
            'materias' => $subjectOptions,
            'estudiantes' => $availableStudents,
            'estudiantes_disponibles' => $availableStudents,
        ]]);
    }

    private function boundedCatalog(Builder $query, Request $request,
        string $searchParam, array $selectedIds): Collection
    {
        $base = clone $query;
        $term = trim((string) $request->query($searchParam, ''));
        $items = $query->when($term !== '', fn ($q) => $q->where('nombre', 'like', '%'.$term.'%'))
            ->orderBy('nombre')->orderBy('id')->limit(50)->get();
        foreach (array_unique(array_filter($selectedIds)) as $id) {
            if (! $items->contains('id', $id) && ($selected = (clone $base)->find($id))) {
                $items->push($selected);
            }
        }

        return $items;
    }

    private function selectedByToken(Builder $query, string $resource, mixed $token): ?Model
    {
        return OpaqueUrlToken::find($resource, $token, clone $query);
    }

    public function planilla(Request $request, int $asignacion, int $periodo): JsonResponse
    {
        $assignment = AsignacionDocente::findOrFail($asignacion);
        $this->book->authorizeAssignment($request->user(), $assignment);
        $period = Periodo::where('ano_lectivo_id', $assignment->ano_lectivo_id)->findOrFail($periodo);
        $year = AnoLectivo::findOrFail($assignment->ano_lectivo_id);
        $config = app(SieeConfiguration::class)->resolve($year);
        $visualService = app(EscalaVisualService::class);
        $visualScale = $visualService->forGroup($assignment->grupo);
        $components = ComponenteEvaluacion::with('actividades')->where('asignacion_id', $asignacion)->where('periodo_id', $periodo)->orderBy('id')->get();
        // El modelo de usuario aún no separa nombres y apellidos.
        $roster = Matricula::with('estudiante:id,name')
            ->where('grupo_id', $assignment->grupo_id)->where('estado', 'activa')->get()
            ->sort(fn (Matricula $a, Matricula $b) => strcmp(StudentRosterName::sortKey($a->estudiante->name), StudentRosterName::sortKey($b->estudiante->name))
                ?: ($a->id <=> $b->id))->values();
        $enrollmentPage = new LengthAwarePaginator($roster, $roster->count(), max(1, $roster->count()), 1);
        $enrollments = $roster;
        $previewRows = $request->attributes->get('grade_preview');
        if ($previewRows !== null) {
            $enrollments = $roster->whereIn('id', array_column($previewRows, 'matricula_id'))->values();
        }
        $grades = Calificacion::whereIn('matricula_id', $enrollments->pluck('id'))
            ->whereIn('actividad_id', $components->flatMap(fn ($c) => $c->actividades->pluck('id')))->get();
        if ($previewRows !== null) {
            RecognizedPeriodGrades::requireLocalGrades($enrollments->pluck('id'), $assignment->materia_id, $periodo);
            $grades = $this->book->previewGrades($request->user(), $assignment,
                $grades, $components, $enrollments, $previewRows, $config, $visualScale);
        }
        $gradesByEnrollment = $grades->groupBy('matricula_id');
        $componentManuals = $this->book->componentManuals($components->modelKeys(), $enrollments->pluck('id'));
        $manualResults = $config['modo_asignatura'] === 'MANUAL'
            ? DB::table('resultados_manuales_materia')->where('asignacion_id', $assignment->id)
                ->where('periodo_id', $period->id)->whereIn('matricula_id', $enrollments->pluck('id'))
                ->get()->keyBy('matricula_id') : collect();
        $periodConfig = $this->book->periodConfig($config, $period);
        $external = RecognizedPeriodGrades::forEnrollments($enrollments->pluck('id'), $assignment->materia_id, $periodo);
        $results = $enrollments->mapWithKeys(fn (Matricula $enrollment) => [$enrollment->id =>
            $external->get($enrollment->id, $assignment->materia_id, $periodo)
                ?? $this->book->resultFromLoaded($components, $gradesByEnrollment->get($enrollment->id, collect())->keyBy('actividad_id'),
                    $periodConfig, $manualResults->get($enrollment->id), $componentManuals->get($enrollment->id, collect()))]);
        $presentResult = function (array $raw, ?string $provisional = null) use ($visualScale, $visualService): array {
            $presentable = $visualScale ? $visualService->decorate($raw, $visualScale->opciones, $provisional) : $raw;

            return [...PublicEval::result($presentable, $visualScale !== null),
                'provisional' => $visualScale ? null : $provisional];
        };

        if ($request->boolean('opaque')) {
            return response()->json(['data' => [
                'editable' => $year->estado === 'en_curso' && $period->estado === 'abierto'
                    && ($request->user()->can('notas.editar_no_dicta') || ($assignment->docente_id == $request->user()->id && $request->user()->can('notas.registrar_materia_asignada')))
                    && ($config['modo_asignatura'] === 'MANUAL' || ! ($period->configuracion_notas['usar_preinformes'] ?? false)
                        || app(AcademicPlanAccess::class)->preinformes()),
                'requiere_motivo' => $this->book->requiresReason($request->user(), $assignment),
                'permisos' => collect(['crear', 'editar', 'eliminar'])->mapWithKeys(fn ($action) => [$action => $request->user()->can('notas.actividades.'.$action)])
                    ->put('configurar', $request->user()->can('notas.planilla.configurar'))
                    ->put('proponer_equivalencias', $assignment->docente_id == $request->user()->id && $request->user()->can(CertifiedExternalGrades::PROPOSE)),
                'secciones' => app(FlexibleGradingService::class)->sections($period, $components),
                'usa_preinformes' => (bool) ($period->configuracion_notas['usar_preinformes'] ?? false),
                'modo_preinformes' => $period->configuracion_notas['modo'] ?? null,
                'estructura_anterior' => $components->where('es_directo', false)->whereNull('preinforme_id')->isNotEmpty(),
                'periodo' => PublicEval::period($period),
                'configuracion' => PublicEval::config($config),
                'escala_visual' => $visualService->present($visualScale),
                'componentes' => $components->map(PublicEval::component(...)),
                'matriculas' => $enrollments->map(fn (Matricula $enrollment) => [
                    ...PublicEval::enrollment($enrollment),
                    'nombre_lista' => StudentRosterName::display($enrollment->estudiante->name),
                ]),
                'pagination' => ['matriculas' => $this->paginationMeta($enrollmentPage)],
                'calificaciones' => $grades->map(fn (Calificacion $grade) => PublicEval::grade($grade, $visualScale !== null)),
                'resultados' => $enrollments->map(fn (Matricula $enrollment) => [
                    'matricula_token' => PublicEval::token('matricula', $enrollment->id),
                    ...$presentResult($results->get($enrollment->id),
                        $this->book->provisionalFromResult($results->get($enrollment->id), $config)),
                    ...(($results[$enrollment->id]['origen'] ?? null) === 'pendiente_consolidacion' && $config['modo_asignatura'] === 'MANUAL'
                        ? ['resultado_tramo' => $presentResult($this->book->manualSubjectResult($manualResults->get($enrollment->id), $config))] : []),
                    'secciones' => $external->get($enrollment->id, $assignment->materia_id, $periodo) !== null
                        && !isset($results[$enrollment->id]['intervalos_grupo']) ? [] : $components->map(function ($component) use ($gradesByEnrollment, $componentManuals, $enrollment, $config, $presentResult) {
                        $result = $this->book->componentResult($component,
                            $gradesByEnrollment->get($enrollment->id, collect())->keyBy('actividad_id'), $config,
                            $componentManuals->get($enrollment->id, collect())->get($component->id));

                        return ['componente_token' => PublicEval::token('componente-evaluacion', $component->id),
                            ...$presentResult($result, $this->book->provisionalFromResult($result, $config))];
                    }),
                ]),
            ]]);
        }

        return response()->json(['data' => [
            'editable' => $year->estado === 'en_curso' && $period->estado === 'abierto', 'configuracion' => $config,
            'componentes' => $components->map(fn (ComponenteEvaluacion $component) => [
                ...$component->toArray(),
                'url_token' => OpaqueUrlToken::for('componente-evaluacion', $component->id),
                'actividades' => $component->actividades->map(fn (ActividadEvaluacion $activity) => [
                    ...$activity->toArray(),
                    'url_token' => OpaqueUrlToken::for('actividad-evaluacion', $activity->id),
                ]),
            ]),
            'matriculas' => $enrollments->map(fn (Matricula $enrollment) => [
                ...$enrollment->toArray(), 'url_token' => OpaqueUrlToken::for('matricula', $enrollment->id),
                'nombre_lista' => StudentRosterName::display($enrollment->estudiante->name),
            ]),
            'pagination' => ['matriculas' => $this->paginationMeta($enrollmentPage)],
            'calificaciones' => $grades
                ->map(fn (Calificacion $grade) => [...$grade->toArray(),
                    'matricula_token' => OpaqueUrlToken::for('matricula', $grade->matricula_id),
                    'actividad_token' => OpaqueUrlToken::for('actividad-evaluacion', $grade->actividad_id),
                ]),
            'resultados' => $enrollments->map(fn (Matricula $enrollment) => [
                'matricula_id' => $enrollment->id,
                'matricula_token' => OpaqueUrlToken::for('matricula', $enrollment->id),
                ...$results->get($enrollment->id),
            ]),
        ]]);
    }

    public function componente(Request $request, ?int $id = null): JsonResponse
    {
        if ($request->boolean('opaque')) {
            abort_unless($request->user()->can('notas.planilla.configurar'), 403);
        }
        $data = $request->validate([
            'asignacion_id' => ['required', 'integer'], 'periodo_id' => ['required', 'integer'],
            'nombre' => ['required', 'string', 'max:120'], 'peso' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
            'modo' => ['required', Rule::in(['SIMPLE_AVERAGE', 'WEIGHTED_AVERAGE'])],
        ]);
        $assignment = AsignacionDocente::findOrFail($data['asignacion_id']);
        $this->book->authorizeAssignment($request->user(), $assignment, write: true);
        $component = DB::transaction(function () use ($data, $assignment, $request, $id) {
            $period = $this->book->writable($assignment, $data['periodo_id']);
            abort_if($period->configuracion_notas !== null, 422, 'Gestiona las actividades desde la planilla y los preinformes desde su configuración.');
            $component = $id ? ComponenteEvaluacion::where('asignacion_id', $assignment->id)->where('periodo_id', $data['periodo_id'])->findOrFail($id) : new ComponenteEvaluacion;
            abort_if($component->exists && $component->modo === 'MANUAL'
                && DB::table('resultados_manuales_componente')->where('componente_id', $component->id)->where('estado', 'vigente')->exists(), 422,
                'Hay resultados manuales vigentes. Anúlalos antes de cambiar este componente.');
            abort_if(ComponenteEvaluacion::where('asignacion_id', $assignment->id)->where('periodo_id', $data['periodo_id'])->where('nombre', $data['nombre'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 422, 'Ya existe un componente con ese nombre.');
            $previous = $component->exists ? $component->toArray() : null;
            $component->fill([...$data, 'version' => ($component->version ?? 0) + 1])->save();
            AuditLogger::tenant($request->user(), $previous ? 'UPDATE' : 'CREATE', 'componente_evaluacion', (string) $component->id, $previous, $component->toArray());

            return $component;
        });

        if ($request->boolean('opaque')) {
            return response()->json(['data' => PublicEval::component($component)], $id ? 200 : 201);
        }

        return response()->json(['data' => [...$component->toArray(),
            'url_token' => OpaqueUrlToken::for('componente-evaluacion', $component->id)]], $id ? 200 : 201);
    }

    public function actividad(Request $request, ?int $id = null): JsonResponse
    {
        if ($request->boolean('opaque')) {
            abort_unless($request->user()->can($id ? 'notas.actividades.editar' : 'notas.actividades.crear'), 403);
        }
        $data = $request->validate([
            'componente_id' => ['required', 'integer'], 'nombre' => ['required', 'string', 'max:160'],
            'fecha' => ['required', 'date_format:Y-m-d'], 'peso' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,4'],
        ]);
        $component = ComponenteEvaluacion::findOrFail($data['componente_id']);
        $this->book->authorizeAssignment($request->user(), $component->asignacion, write: true);
        $activity = DB::transaction(function () use ($data, $component, $request, $id) {
            $period = $this->book->writable($component->asignacion, $component->periodo_id);
            $component->refresh();
            abort_if($component->modo === 'MANUAL', 422, 'Un componente manual no admite actividades.');
            abort_if($period->configuracion_notas !== null || $component->es_directo, 422, 'Gestiona esta actividad desde la planilla actualizada.');
            abort_if($data['fecha'] < $period->fecha_inicio->toDateString() || $data['fecha'] > $period->fecha_fin->toDateString(), 422, 'La actividad debe estar dentro de las fechas del período.');
            $activity = $id ? ActividadEvaluacion::where('componente_id', $component->id)->lockForUpdate()->findOrFail($id) : new ActividadEvaluacion;
            $sheets = app(FlexibleGradingService::class);
            $data['peso'] = $sheets->activityWeight($component, $data['peso'] ?? null, $activity);
            $sheets->assertActivityWeight($component, $data['peso'], $activity->exists ? $activity->id : null);
            $previous = $activity->exists ? $activity->toArray() : null;
            $activity->fill([...$data, 'version' => ($activity->version ?? 0) + 1])->save();
            AuditLogger::tenant($request->user(), $previous ? 'UPDATE' : 'CREATE', 'actividad_evaluacion', (string) $activity->id, $previous, $activity->toArray());

            return $activity;
        });

        if ($request->boolean('opaque')) {
            return response()->json(['data' => PublicEval::activity($activity)], $id ? 200 : 201);
        }

        return response()->json(['data' => [...$activity->toArray(),
            'url_token' => OpaqueUrlToken::for('actividad-evaluacion', $activity->id)]], $id ? 200 : 201);
    }

    public function preview(Request $request, int $asignacion, int $periodo): JsonResponse
    {
        $assignment = AsignacionDocente::findOrFail($asignacion);
        $this->book->authorizeAssignment($request->user(), $assignment, write: true);
        $period = Periodo::where('ano_lectivo_id', $assignment->ano_lectivo_id)->findOrFail($periodo);
        abort_unless($period->estado === 'abierto' && $assignment->anoLectivo->estado === 'en_curso', 422,
            'El año debe estar en curso y el período abierto.');
        if ($period->configuracion_notas['usar_preinformes'] ?? false) {
            app(AcademicPlanAccess::class)->requirePreinformes();
        }
        $data = $request->validate([
            'notas' => ['required', 'array', 'min:1', 'max:1000'],
            'notas.*.actividad_id' => ['required', 'integer'], 'notas.*.matricula_id' => ['required', 'integer'],
            'notas.*.valor' => ['present', 'nullable', 'numeric', 'decimal:0,8'],
            'notas.*.version' => ['required', 'integer', 'min:0'],
            'notas.*.escala_opcion_token' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{24}\z/'],
        ]);
        $request->attributes->set('grade_preview', $data['notas']);

        return $this->planilla($request, $asignacion, $periodo)->header('Cache-Control', 'private, no-store');
    }

    public function notas(Request $request, int $asignacion, int $periodo): JsonResponse
    {
        $rows = $request->input('notas');
        if (is_array($rows)) {
            foreach ($rows as &$row) {
                if (is_array($row) && isset($row['valor']) && is_string($row['valor'])) {
                    $row['valor'] = str_replace(',', '.', trim($row['valor']));
                }
            }
            unset($row);
            $request->merge(['notas' => $rows]);
        }
        $data = $request->validate([
            'notas' => ['required', 'array', 'min:1', 'max:1000'],
            'notas.*.actividad_id' => ['required', 'integer'], 'notas.*.matricula_id' => ['required', 'integer'],
            'notas.*.valor' => ['present', 'nullable', 'numeric', 'decimal:0,8'], 'notas.*.version' => ['required', 'integer', 'min:0'],
            'notas.*.escala_opcion_token' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{24}\z/'],
            'notas.*.observacion' => ['nullable', 'string', 'max:1000'],
            'notas.*.motivo' => [$this->book->requiresReason($request->user(), AsignacionDocente::findOrFail($asignacion)) ? 'required' : 'nullable', 'string', 'min:3', 'max:500'],
        ]);
        $this->book->saveGrades($request->user(), AsignacionDocente::findOrFail($asignacion), $periodo, $data['notas']);

        return $this->planilla($request, $asignacion, $periodo);
    }

    public function resultadoManual(Request $request, int $asignacion, int $periodo, int $matricula): JsonResponse
    {
        $data = $request->validate([
            'valor' => ['present', 'nullable', 'numeric', 'decimal:0,8'],
            'escala_opcion_token' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{24}\z/'],
            'motivo' => ['required', 'string', 'min:10', 'max:1000'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        $reason = trim($data['motivo']);
        abort_if(mb_strlen($reason) < 10, 422, 'Escribe un motivo claro de al menos diez caracteres.');
        $assignment = AsignacionDocente::findOrFail($asignacion);
        $this->book->authorizeAssignment($request->user(), $assignment, write: true);
        $enrollment = Matricula::findOrFail($matricula);
        abort_unless($enrollment->estado === 'activa' && $enrollment->grupo_id === $assignment->grupo_id
            && $enrollment->ano_lectivo_id === $assignment->ano_lectivo_id, 422,
            'La matrícula no pertenece a esta planilla activa.');

        DB::transaction(function () use ($request, $assignment, $periodo, $enrollment, $data, $reason): void {
            $this->book->writable($assignment, $periodo);
            RecognizedPeriodGrades::requireLocalGrades([$enrollment->id], $assignment->materia_id, $periodo);
            $config = app(SieeConfiguration::class)->resolve(AnoLectivo::findOrFail($assignment->ano_lectivo_id));
            abort_unless($config['modo_asignatura'] === 'MANUAL', 422,
                'El SIEE de este año no habilita la definitiva manual de materia.');
            $visualScale = app(EscalaVisualService::class)->forGroup($assignment->grupo);
            $manualValue = $data['valor'];
            if ($visualScale) {
                abort_if($manualValue !== null, 422, 'Selecciona una categoría visual, no una nota numérica.');
                $choiceToken = $data['escala_opcion_token'] ?? null;
                $choice = $choiceToken ? $visualScale->opciones->first(fn ($option) => OpaqueUrlToken::for('escala-opcion', $option->id) === $choiceToken) : null;
                abort_if($choiceToken && ! $choice, 422, 'La categoría no pertenece a la escala visual del grupo.');
                $manualValue = $choice?->valor_equivalente;
            } else {
                abort_if(isset($data['escala_opcion_token']), 422, 'Esta materia usa una escala numérica.');
            }
            if ($manualValue !== null) {
                $value = BigDecimal::of((string) $manualValue);
                abort_if($value->isLessThan((string) $config['valor_min'])
                    || $value->isGreaterThan((string) $config['valor_max']), 422,
                    'La definitiva está fuera de la escala configurada.');
            }
            $key = ['matricula_id' => $enrollment->id, 'asignacion_id' => $assignment->id, 'periodo_id' => $periodo];
            $previous = DB::table('resultados_manuales_materia')->where($key)->lockForUpdate()->first();
            abort_unless((int) ($previous->version ?? 0) === (int) $data['version'], 409,
                'Otra persona modificó esta definitiva. Recarga la planilla.');
            abort_if($manualValue === null && (! $previous || $previous->estado !== 'vigente'), 422,
                'No hay una definitiva manual vigente para anular.');
            $values = ['valor' => $manualValue, 'estado' => $manualValue === null ? 'anulado' : 'vigente',
                'motivo' => $reason, 'version' => (int) ($previous->version ?? 0) + 1,
                'updated_by' => $request->user()->id, 'updated_at' => now()];
            if ($previous) {
                DB::table('resultados_manuales_materia')->where('id', $previous->id)->update($values);
                $id = $previous->id;
            } else {
                $id = DB::table('resultados_manuales_materia')->insertGetId([...$key, ...$values, 'created_at' => now()]);
            }
            AuditLogger::tenant($request->user(), $manualValue === null ? 'ANULAR' : ($previous ? 'UPDATE' : 'CREATE'),
                'resultado_manual_materia', (string) $id, $previous ? (array) $previous : null,
                [...$key, ...$values], $reason);
        });

        return $this->planilla($request, $asignacion, $periodo);
    }

    public function resultadoManualComponente(Request $request, int $asignacion, int $periodo, int $componente, int $matricula): JsonResponse
    {
        $data = $request->validate([
            'valor' => ['present', 'nullable', 'numeric', 'decimal:0,8'],
            'escala_opcion_token' => ['nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{24}\z/'],
            'motivo' => ['required', 'string', 'min:10', 'max:1000'],
            'version' => ['required', 'integer', 'min:0'],
        ]);
        $reason = trim($data['motivo']);
        abort_if(mb_strlen($reason) < 10, 422, 'Escribe un motivo claro de al menos diez caracteres.');
        $assignment = AsignacionDocente::findOrFail($asignacion);
        $this->book->authorizeAssignment($request->user(), $assignment, write: true);
        $enrollment = Matricula::findOrFail($matricula);
        abort_unless($enrollment->estado === 'activa' && $enrollment->grupo_id === $assignment->grupo_id
            && $enrollment->ano_lectivo_id === $assignment->ano_lectivo_id, 422,
            'La matrícula no pertenece a esta planilla activa.');

        DB::transaction(function () use ($request, $assignment, $periodo, $componente, $enrollment, $data, $reason): void {
            $period = $this->book->writable($assignment, $periodo);
            RecognizedPeriodGrades::requireLocalGrades([$enrollment->id], $assignment->materia_id, $periodo);
            $component = ComponenteEvaluacion::where('asignacion_id', $assignment->id)
                ->where('periodo_id', $period->id)->findOrFail($componente);
            abort_unless($component->modo === 'MANUAL', 422, 'Este componente no usa resultados manuales.');
            $config = app(SieeConfiguration::class)->resolve(AnoLectivo::findOrFail($assignment->ano_lectivo_id));
            abort_if($config['modo_asignatura'] === 'MANUAL', 422,
                'La definitiva de materia es manual; los componentes no se usan en su cálculo.');
            $visualScale = app(EscalaVisualService::class)->forGroup($assignment->grupo);
            $manualValue = $data['valor'];
            if ($visualScale) {
                abort_if($manualValue !== null, 422, 'Selecciona una categoría visual, no una nota numérica.');
                $choiceToken = $data['escala_opcion_token'] ?? null;
                $choice = $choiceToken ? $visualScale->opciones->first(fn ($option) => OpaqueUrlToken::for('escala-opcion', $option->id) === $choiceToken) : null;
                abort_if($choiceToken && ! $choice, 422, 'La categoría no pertenece a la escala visual del grupo.');
                $manualValue = $choice?->valor_equivalente;
            } else {
                abort_if(isset($data['escala_opcion_token']), 422, 'Esta planilla usa una escala numérica.');
            }
            if ($manualValue !== null) {
                $value = BigDecimal::of((string) $manualValue);
                abort_if($value->isLessThan((string) $config['valor_min'])
                    || $value->isGreaterThan((string) $config['valor_max']), 422,
                    'El resultado está fuera de la escala configurada.');
            }
            $key = ['matricula_id' => $enrollment->id, 'componente_id' => $component->id];
            $previous = DB::table('resultados_manuales_componente')->where($key)->lockForUpdate()->first();
            abort_unless((int) ($previous->version ?? 0) === (int) $data['version'], 409,
                'Otra persona modificó este resultado. Recarga la planilla.');
            abort_if($manualValue === null && (! $previous || $previous->estado !== 'vigente'), 422,
                'No hay un resultado manual vigente para anular.');
            $values = ['valor' => $manualValue, 'estado' => $manualValue === null ? 'anulado' : 'vigente',
                'motivo' => $reason, 'version' => (int) ($previous->version ?? 0) + 1,
                'updated_by' => $request->user()->id, 'updated_at' => now()];
            if ($previous) {
                DB::table('resultados_manuales_componente')->where('id', $previous->id)->update($values);
                $id = $previous->id;
            } else {
                $id = DB::table('resultados_manuales_componente')->insertGetId([...$key, ...$values, 'created_at' => now()]);
            }
            AuditLogger::tenant($request->user(), $manualValue === null ? 'ANULAR' : ($previous ? 'UPDATE' : 'CREATE'),
                'resultado_manual_componente', (string) $id, $previous ? (array) $previous : null,
                [...$key, ...$values], $reason);
        });

        return $this->planilla($request, $asignacion, $periodo);
    }

    public function boletin(Request $request, int $id): JsonResponse
    {
        $enrollment = Matricula::with(['estudiante:id,name', 'grupo.grado'])->findOrFail($id);
        abort_unless($this->book->manages($request->user()) || $this->book->canReadAssignedReport($request->user(), $enrollment)
            || ($enrollment->estudiante_id == $request->user()->id && $request->user()->can('notas.ver_propias')
                && Matricula::conAccesoEstudiantil()->whereKey($enrollment->id)->exists()), 403);
        $report = $this->book->report($enrollment);
        AuditLogger::tenant($request->user(), 'READ', 'boletin_preliminar', (string) $id);

        return response()->json(['data' => $request->boolean('opaque') ? PublicEval::report($report) : $report]);
    }
}
