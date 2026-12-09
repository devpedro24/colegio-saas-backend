<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Academico\AnoLectivo;
use App\Models\Academico\AsignacionDocente;
use App\Models\Academico\Calificacion;
use App\Models\Academico\ComponenteEvaluacion;
use App\Models\Academico\Grupo;
use App\Models\Academico\Matricula;
use App\Models\Academico\MetodoAprobacion;
use App\Models\Academico\Periodo;
use App\Models\Academico\Preinforme;
use App\Models\Academico\RecuperacionAcademica;
use App\Models\User;
use App\Services\Ingreso\SplitPeriodGrades;
use App\Support\AcademicDecimal;
use App\Support\Audit\AuditLogger;
use App\Support\OpaqueUrlToken;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GradebookService
{
    public function manages(User $user): bool
    {
        return $user->can('notas.ver_consolidado_todos') || $user->can('notas.editar_no_dicta');
    }

    public function canManageEnrollment(User $user): bool
    {
        return $user->can('academico.matriculas.gestionar');
    }

    public function canReadAssignedReport(User $user, Matricula $enrollment): bool
    {
        return $this->canReadGroupReport($user, $enrollment->grupo_id, $enrollment->ano_lectivo_id);
    }

    public function canReadGroupReport(User $user, int $groupId, int $yearId): bool
    {
        if (! $user->can('boletines.grupo.ver')) {
            return false;
        }

        return AsignacionDocente::where('docente_id', $user->id)
            ->where('grupo_id', $groupId)
            ->where('ano_lectivo_id', $yearId)
            ->whereNull('deleted_at')->exists()
            || DB::table('directores_grupo as director')
                ->join('grupos as grupo', 'grupo.id', '=', 'director.grupo_id')
                ->where('director.docente_id', $user->id)
                ->where('grupo.id', $groupId)
                ->where('grupo.ano_lectivo_id', $yearId)
                ->where('grupo.estado', Grupo::ESTADO_ACTIVO)
                ->whereNull('grupo.deleted_at')->exists();
    }

    public function requiresReason(User $actor, AsignacionDocente $assignment): bool
    {
        // El docente asignado registra notas ordinarias sin justificar cada lote.
        // La edición delegada de una planilla ajena sí pide un motivo auditado.
        return $assignment->docente_id !== $actor->id;
    }

    public function provisionalFromResult(array $result, array $config): ?string
    {
        if (($result['estado'] ?? null) === 'calculado') {
            return null;
        }

        return isset($result['trace']) ? AcademicDecimal::normalize(
            app(GradeCalculationService::class)->provisional($result['trace'], $config)) : null;
    }

    public function authorizeAssignment(User $user, AsignacionDocente $assignment, bool $write = false): void
    {
        $assigned = $assignment->docente_id == $user->id
            && $user->can('notas.registrar_materia_asignada');
        $allowed = $write
            ? $user->can('notas.editar_no_dicta') || $assigned
            : $this->manages($user) || $assigned;
        abort_unless($allowed, 403);
    }

    /** Dentro de una transacción: todos los escritores toman los mismos locks. */
    public function writable(AsignacionDocente $assignment, int $periodId): Periodo
    {
        $year = AnoLectivo::lockForUpdate()->findOrFail($assignment->ano_lectivo_id);
        $period = Periodo::where('ano_lectivo_id', $year->id)->lockForUpdate()->findOrFail($periodId);
        abort_unless($year->estado === 'en_curso' && $period->estado === 'abierto', 422, 'El año debe estar en curso y el período abierto para registrar o modificar notas.');

        return $period;
    }

    public function saveGrades(User $actor, AsignacionDocente $assignment, int $periodId, array $rows): void
    {
        $this->authorizeAssignment($actor, $assignment, write: true);
        DB::transaction(function () use ($actor, $assignment, $periodId, $rows) {
            $period = $this->writable($assignment, $periodId);

            $config = app(SieeConfiguration::class)->resolve(AnoLectivo::findOrFail($assignment->ano_lectivo_id));
            abort_if($config['modo_asignatura'] === 'MANUAL',
                422, 'Esta asignatura usa una definitiva manual; registra el resultado en la columna de definitiva.');
            if ($period->configuracion_notas['usar_preinformes'] ?? false) {
                app(AcademicPlanAccess::class)->requirePreinformes();
            }
            $visualScale = app(EscalaVisualService::class)->forGroup(Grupo::findOrFail($assignment->grupo_id));
            $visualChoices = $visualScale?->opciones->mapWithKeys(fn ($choice) => [
                OpaqueUrlToken::for('escala-opcion', $choice->id) => $choice,
            ]);
            $activities = DB::table('actividades_evaluacion as a')->join('componentes_evaluacion as c', 'c.id', '=', 'a.componente_id')
                ->where('c.asignacion_id', $assignment->id)->where('c.periodo_id', $periodId)->pluck('a.fecha', 'a.id')->all();
            abort_if(SplitPeriodGrades::outsideDates($assignment, $periodId, $activities, $rows) !== [], 422,
                'La fecha de la actividad está fuera del tramo cursado en este grupo.');
            $manualActivityIds = DB::table('actividades_evaluacion as a')->join('componentes_evaluacion as c', 'c.id', '=', 'a.componente_id')
                ->where('c.asignacion_id', $assignment->id)->where('c.periodo_id', $periodId)
                ->where('c.modo', 'MANUAL')->pluck('a.id')->all();
            $enrollments = Matricula::where('grupo_id', $assignment->grupo_id)->where('estado', 'activa')->pluck('id')->all();
            RecognizedPeriodGrades::requireLocalGrades(array_intersect($enrollments, array_column($rows, 'matricula_id')), $assignment->materia_id, $periodId);
            $seen = [];
            foreach ($rows as $row) {
                $key = $row['actividad_id'].':'.$row['matricula_id'];
                abort_if(isset($seen[$key]), 422, 'La misma nota aparece más de una vez.');
                $seen[$key] = true;
                abort_unless(array_key_exists($row['actividad_id'], $activities) && in_array($row['matricula_id'], $enrollments), 422, 'La actividad y el estudiante deben pertenecer a esta asignación.');
                abort_if(in_array($row['actividad_id'], $manualActivityIds), 422, 'Este componente usa resultado manual; no admite notas de actividades.');
                $choiceToken = $row['escala_opcion_token'] ?? null;
                if ($visualScale) {
                    abort_if($row['valor'] !== null, 422, 'En esta planilla selecciona una carita, no una nota numérica.');
                    $choice = $choiceToken ? $visualChoices->get($choiceToken) : null;
                    abort_if($choiceToken && ! $choice, 422, 'La categoría no pertenece a la escala del grupo.');
                    $gradeValue = $choice?->valor_equivalente;
                } else {
                    abort_if($choiceToken, 422, 'Esta planilla usa notas numéricas.');
                    $choice = null;
                    $gradeValue = $row['valor'];
                }
                if ($gradeValue !== null) {
                    $value = BigDecimal::of((string) $gradeValue);
                    abort_if($value->isLessThan($config['valor_min']) || $value->isGreaterThan($config['valor_max']), 422, 'La nota está fuera de la escala configurada.');
                }
                $grade = Calificacion::where('actividad_id', $row['actividad_id'])->where('matricula_id', $row['matricula_id'])->first();
                abort_unless(($grade?->version ?? 0) === (int) $row['version'], 409, 'Otra persona modificó una nota. Recarga la planilla antes de guardar.');
                $previous = $grade?->toArray();
                $grade ??= new Calificacion(['actividad_id' => $row['actividad_id'], 'matricula_id' => $row['matricula_id']]);
                $grade->fill(['valor' => $gradeValue, 'escala_opcion_id' => $choice?->id,
                    'observacion' => $row['observacion'] ?? null, 'updated_by' => $actor->id,
                    'version' => ($grade->version ?? 0) + 1])->save();
                AuditLogger::tenant($actor, $previous ? 'UPDATE' : 'CREATE', 'calificacion', (string) $grade->id, $previous, $grade->toArray(), $row['motivo'] ?? null);
            }
        });
    }

    /** Ninguna nota pendiente se convierte en cero. Los derivados se calculan bajo demanda. */
    public function previewGrades(User $actor, AsignacionDocente $assignment, Collection $grades, Collection $components,
        Collection $enrollments, array $rows, array $config, ?object $visualScale): Collection
    {
        $this->authorizeAssignment($actor, $assignment, write: true);
        abort_if($config['modo_asignatura'] === 'MANUAL', 422, 'Esta asignatura usa una definitiva manual.');
        $activities = $components->flatMap(fn ($component) => $component->actividades)
            ->mapWithKeys(fn ($activity) => [$activity->id => $components->firstWhere('id', $activity->componente_id)->modo]);
        $choices = $visualScale?->opciones->keyBy(fn ($choice) => OpaqueUrlToken::for('escala-opcion', $choice->id));
        $preview = $grades->keyBy(fn ($grade) => $grade->actividad_id.':'.$grade->matricula_id);
        abort_if(SplitPeriodGrades::outsideDates($assignment, $components->first()?->periodo_id ?? 0,
            $components->flatMap->actividades->pluck('fecha', 'id')->all(), $rows) !== [], 422,
            'La fecha de la actividad está fuera del tramo cursado en este grupo.');
        $seen = [];
        foreach ($rows as $row) {
            $key = $row['actividad_id'].':'.$row['matricula_id'];
            abort_if(isset($seen[$key]), 422, 'La misma nota aparece más de una vez.');
            $seen[$key] = true;
            abort_unless($activities->has($row['actividad_id']) && $enrollments->contains('id', $row['matricula_id']), 404);
            abort_if($activities->get($row['actividad_id']) === 'MANUAL', 422, 'Este componente usa resultado manual.');
            $current = $preview->get($key);
            abort_unless(($current?->version ?? 0) === $row['version'], 409, 'La nota cambió. Revisa la planilla antes de guardar.');
            $choiceToken = $row['escala_opcion_token'] ?? null;
            $choice = $choiceToken ? $choices?->get($choiceToken) : null;
            abort_if($visualScale ? $row['valor'] !== null || ($choiceToken && ! $choice) : (bool) $choiceToken, 422,
                'Usa la escala de calificación configurada para el grupo.');
            $value = $visualScale ? $choice?->valor_equivalente : $row['valor'];
            if ($value !== null) {
                abort_if(BigDecimal::of((string) $value)->isLessThan($config['valor_min'])
                    || BigDecimal::of((string) $value)->isGreaterThan($config['valor_max']), 422, 'La nota está fuera de la escala configurada.');
            }
            // Detached models only: preview never saves, audits or broadcasts an academic change.
            $grade = $current ? clone $current : new Calificacion(['actividad_id' => $row['actividad_id'], 'matricula_id' => $row['matricula_id']]);
            $grade->valor = $value;
            $grade->escala_opcion_id = $choice?->id;
            $grade->version = $current?->version ?? 0;
            $preview->put($key, $grade);
        }

        return $preview->values();
    }

    public function subjectResult(AsignacionDocente $assignment, Matricula $enrollment, Periodo $period, array $config): array
    {
        $external = RecognizedPeriodGrades::forEnrollments([$enrollment->id], $assignment->materia_id, $period->id)
            ->get($enrollment->id, $assignment->materia_id, $period->id);
        if ($external !== null) {
            return $external;
        }

        return $this->localSubjectResult($assignment, $enrollment, $period, $config);
    }

    public function localSubjectResult(AsignacionDocente $assignment, Matricula $enrollment, Periodo $period, array $config): array
    {
        if ($config['modo_asignatura'] === 'MANUAL') {
            $manual = DB::table('resultados_manuales_materia')->where('matricula_id', $enrollment->id)
                ->where('asignacion_id', $assignment->id)->where('periodo_id', $period->id)->first();

            return $this->manualSubjectResult($manual, $config);
        }
        $components = ComponenteEvaluacion::with('actividades')->where('asignacion_id', $assignment->id)->where('periodo_id', $period->id)->get();
        $grades = Calificacion::where('matricula_id', $enrollment->id)->whereIn('actividad_id', $components->flatMap(fn ($c) => $c->actividades->pluck('id')))->get()->keyBy('actividad_id');
        $componentManuals = $this->componentManuals($components->modelKeys(), collect([$enrollment->id]))->get($enrollment->id, collect());

        return $this->resultFromLoaded($components, $grades, $this->periodConfig($config, $period), null, $componentManuals);
    }

    public function periodConfig(array $config, Periodo $period): array
    {
        $config['_periodo'] = $period->configuracion_notas;
        if ($period->configuracion_notas['usar_preinformes'] ?? false) {
            $config['_preinformes'] = Preinforme::where('periodo_id', $period->id)->orderBy('orden')->get();
        }

        return $config;
    }

    /** Pure calculation over already authorized, scoped data. No per-student queries. */
    public function resultFromLoaded(Collection $components, Collection $grades, array $config, ?object $manual = null, ?Collection $componentManuals = null): array
    {
        if ($config['modo_asignatura'] === 'MANUAL') {
            return $this->manualSubjectResult($manual, $config);
        }
        if ($config['_periodo']['usar_preinformes'] ?? false) {
            $inputs = $config['_preinformes']->map(function ($pre) use ($components, $grades, $componentManuals) {
                $component = $components->firstWhere('preinforme_id', $pre->id);

                return ['reference' => 'preinforme:'.$pre->id, 'label' => $pre->nombre, 'weight' => $pre->peso,
                    'node' => $component ? $this->componentNode($component, $grades, $componentManuals) :
                        ['mode' => 'SIMPLE_AVERAGE', 'inputs' => []]];
            })->all();

            return $this->calculate(['mode' => $config['_periodo']['modo'], 'inputs' => $inputs], $config);
        }
        if ($components->count() === 1 && $components->first()->es_directo) {
            $component = $components->first();

            return $this->calculate($this->componentNode($component, $grades, $componentManuals), $config);
        }
        $inputs = $components->map(fn ($component) => [
            'reference' => 'componente:'.$component->id, 'label' => $component->nombre, 'weight' => $component->peso,
            'node' => $this->componentNode($component, $grades, $componentManuals),
        ])->all();

        return $this->calculate(['mode' => $config['modo_asignatura'], 'inputs' => $inputs], $config);
    }

    /** Componentes manuales aportan su valor al mismo árbol exacto que los calculados. */
    private function componentNode(ComponenteEvaluacion $component, Collection $grades, ?Collection $manuals): array
    {
        if ($component->modo === 'MANUAL') {
            $manual = $manuals?->get($component->id);

            return ['mode' => 'MANUAL', 'manual' => $manual?->estado === 'vigente' ? $manual->valor : null];
        }

        return ['mode' => $component->modo, 'inputs' => $component->actividades->map(fn ($activity) => [
            'reference' => 'actividad:'.$activity->id, 'label' => $activity->nombre, 'weight' => $activity->peso,
            'value' => $grades->get($activity->id)?->valor,
        ])->all()];
    }

    public function componentResult(ComponenteEvaluacion $component, Collection $grades, array $config, ?object $manual): array
    {
        $result = $this->calculate($this->componentNode($component, $grades, collect([$component->id => $manual])), $config);

        return $component->modo === 'MANUAL' ? [...$result, 'origen' => 'manual',
            'manual_version' => (int) ($manual->version ?? 0)] : $result;
    }

    /** Consulta agrupada: nunca una lectura por estudiante en boletines o planillas. */
    public function componentManuals(array $componentIds, Collection $enrollmentIds): Collection
    {
        if ($componentIds === [] || $enrollmentIds->isEmpty()) {
            return collect();
        }

        return DB::table('resultados_manuales_componente')->whereIn('componente_id', $componentIds)
            ->whereIn('matricula_id', $enrollmentIds)->get()
            ->groupBy('matricula_id')->map(fn (Collection $rows) => $rows->keyBy('componente_id'));
    }

    /** El registro manual reemplaza solo la definitiva ordinaria, nunca una actividad ficticia. */
    public function manualSubjectResult(?object $manual, array $config): array
    {
        if (! $manual || $manual->estado !== 'vigente' || $manual->valor === null) {
            return ['estado' => 'pendiente', 'motivo' => 'Falta registrar la definitiva manual de la materia.',
                'manual_version' => (int) ($manual->version ?? 0), 'origen' => 'manual'];
        }

        return [...$this->calculate(['mode' => 'MANUAL', 'manual' => (string) $manual->valor], $config),
            'origen' => 'manual', 'manual_version' => (int) $manual->version,
            'manual_actualizado_en' => $manual->updated_at];
    }

    public function manualAreaResult(?object $manual, array $config): array
    {
        if (! $manual || $manual->estado !== 'vigente' || $manual->valor === null) {
            return ['estado' => 'pendiente', 'motivo' => 'Falta registrar el resultado manual del área.',
                'manual_version' => (int) ($manual->version ?? 0), 'origen' => 'manual'];
        }

        return [...$this->calculate(['mode' => 'MANUAL', 'manual' => (string) $manual->valor], $config),
            'origen' => 'manual', 'manual_version' => (int) $manual->version,
            'manual_actualizado_en' => $manual->updated_at];
    }

    public function calculate(array $node, array $config): array
    {
        try {
            return ['estado' => 'calculado', ...app(GradeCalculationService::class)->result($node, $config)];
        } catch (ValidationException $error) {
            return ['estado' => 'pendiente', 'motivo' => collect($error->errors())->flatten()->first(), 'trace' => $node];
        }
    }

    public function report(Matricula $enrollment, bool $applyAnnualRecoveries = true): array
    {
        $year = AnoLectivo::findOrFail($enrollment->ano_lectivo_id);
        $config = app(SieeConfiguration::class)->resolve($year);
        $periods = Periodo::where('ano_lectivo_id', $year->id)->orderBy('orden')->get();
        $subjects = AsignacionDocente::with('materia.area')->where('grupo_id', $enrollment->grupo_id)
            ->where('ano_lectivo_id', $year->id)->get();
        $curriculum = DB::table('materias_curriculares')->where('ano_lectivo_id', $year->id)->where('grado_id', $enrollment->grupo->grado_id)->get()->keyBy('materia_id');
        $components = ComponenteEvaluacion::with('actividades')->whereIn('asignacion_id', $subjects->modelKeys())
            ->whereIn('periodo_id', $periods->modelKeys())->get();
        $componentManuals = $this->componentManuals($components->modelKeys(), collect([$enrollment->id]))->get($enrollment->id, collect());
        $grades = Calificacion::where('matricula_id', $enrollment->id)
            ->whereIn('actividad_id', $components->flatMap(fn ($c) => $c->actividades->modelKeys()))->get()->keyBy('actividad_id');
        $manualResults = $config['modo_asignatura'] === 'MANUAL'
            ? DB::table('resultados_manuales_materia')->where('matricula_id', $enrollment->id)
                ->whereIn('asignacion_id', $subjects->modelKeys())->whereIn('periodo_id', $periods->modelKeys())
                ->get()->keyBy(fn ($item) => $item->asignacion_id.':'.$item->periodo_id)
            : collect();
        $annualManuals = $config['modo_anual'] === 'MANUAL'
            ? DB::table('resultados_manuales_anuales')->where('matricula_id', $enrollment->id)->get()
                ->keyBy(fn ($item) => $item->materia_id !== null ? 'materia:'.$item->materia_id : 'area:'.$item->area_id)
            : collect();
        $componentsByPeriod = $components->groupBy(fn ($c) => $c->asignacion_id.':'.$c->periodo_id);
        $recoveries = RecuperacionAcademica::where('matricula_id', $enrollment->id)
            ->where('ano_lectivo_id', $year->id)->whereIn('asignacion_id', $subjects->modelKeys())
            ->whereIn('estado', ['aprobada', 'no_aprobada'])->get()
            ->keyBy(fn ($item) => $item->asignacion_id.':'.$item->alcance);
        $periodConfigs = $periods->mapWithKeys(fn ($period) => [$period->id => $this->periodConfig($config, $period)]);
        $external = RecognizedPeriodGrades::forEnrollments([$enrollment->id], group: $enrollment->grupo_id);
        $rows = $subjects->map(function ($assignment) use ($enrollment, $external, $periods, $periodConfigs, $config, $curriculum, $year, $componentsByPeriod, $grades, $manualResults, $annualManuals, $componentManuals, $recoveries, $applyAnnualRecoveries) {
            $results = $periods->map(function ($period) use ($enrollment, $external, $assignment, $componentsByPeriod, $grades, $periodConfigs, $manualResults, $componentManuals, $config, $recoveries) {
                $original = $external->get($enrollment->id, $assignment->materia_id, $period->id)
                    ?? $this->resultFromLoaded($componentsByPeriod->get($assignment->id.':'.$period->id, collect()), $grades,
                        $periodConfigs[$period->id], $manualResults->get($assignment->id.':'.$period->id), $componentManuals);
                $recovery = $recoveries->get($assignment->id.':periodo:'.$period->id);

                return ['periodo_id' => $period->id, ...$this->applyRecovery($original, $recovery, $config)];
            })->all();
            $annual = $this->annual($results, $periods, $year, $config, $annualManuals->get('materia:'.$assignment->materia_id));
            if ($applyAnnualRecoveries) {
                $annual = $this->applyRecovery($annual, $recoveries->get($assignment->id.':anual'), $config);
            }
            $entry = $curriculum->get($assignment->materia_id);

            return ['materia_id' => $assignment->materia_id, 'nombre' => $assignment->materia->nombre,
                'area_id' => $entry ? $entry->area_id : $assignment->materia->area_id, 'peso_area' => $entry?->peso_area,
                'periodos' => $results, 'anual' => $annual];
        });
        // El currículo es obligatorio aunque falte asignar docente. No promediar
        // silenciosamente solo las materias que tienen asignación o calificaciones.
        $missingSubjects = $curriculum->except($subjects->pluck('materia_id')->all());
        $subjectNames = DB::table('materias')->whereIn('id', $missingSubjects->keys())->pluck('nombre', 'id');
        foreach ($missingSubjects as $entry) {
            $pending = ['estado' => 'pendiente', 'motivo' => 'La asignatura aún no tiene asignación para este grupo.'];
            $previousPeriods = $periods->map(fn ($p) => ['periodo_id' => $p->id,
                ...($external->get($enrollment->id, $entry->materia_id, $p->id) ?? $pending)])->all();
            $rows->push([
                'materia_id' => $entry->materia_id,
                'nombre' => $subjectNames->get($entry->materia_id),
                'area_id' => $entry->area_id, 'peso_area' => $entry->peso_area,
                'periodos' => $previousPeriods,
                'anual' => $pending,
            ]);
        }
        $areas = [];
        if ($config['usar_areas']) {
            $areaManuals = $config['modo_area'] === 'MANUAL'
                ? DB::table('resultados_manuales_area')->where('matricula_id', $enrollment->id)
                    ->whereIn('periodo_id', $periods->modelKeys())->get()
                    ->keyBy(fn ($item) => $item->area_id.':'.$item->periodo_id)
                : collect();
            $areaNames = DB::table('areas')->whereIn('id', $rows->pluck('area_id')->filter()->unique())->pluck('nombre', 'id');
            foreach ($rows->whereNotNull('area_id')->groupBy('area_id') as $areaId => $members) {
                $areaResults = $periods->map(function ($period) use ($members, $config, $areaId, $areaManuals) {
                    if ($config['modo_area'] === 'MANUAL') {
                        return ['periodo_id' => $period->id,
                            ...$this->manualAreaResult($areaManuals->get($areaId.':'.$period->id), $config)];
                    }
                    $inputs = $members->map(function ($member) use ($period) {
                        $result = collect($member['periodos'])->firstWhere('periodo_id', $period->id);

                        return ['reference' => 'materia:'.$member['materia_id'], 'weight' => $member['peso_area'], 'value' => $result['exact_value'] ?? null];
                    })->values()->all();

                    return ['periodo_id' => $period->id, ...$this->calculate(['mode' => $config['modo_area'], 'inputs' => $inputs], $config)];
                })->all();
                $areas[] = ['area_id' => $areaId, 'nombre' => $areaNames->get($areaId), 'periodos' => $areaResults, 'anual' => $this->annual($areaResults, $periods, $year, $config, $annualManuals->get('area:'.$areaId))];
            }
        }

        $report = ['tipo' => 'VISTA_PREVIA', 'generado_en' => now()->toIso8601String(), 'institucion' => tenant('name'),
            'estudiante' => $enrollment->estudiante->only('id', 'name'), 'grupo' => $enrollment->grupo->nombre, 'grado' => $enrollment->grupo->grado->nombre,
            'ano' => $year->nombre, 'configuracion' => $config, 'periodos' => $periods->map->only(['id', 'nombre', 'orden', 'peso', 'estado']),
            'periodo_sumatorio' => $year->periodo_sumatorio ? ['orden' => $year->num_periodos + 1, 'nombre' => 'P'.($year->num_periodos + 1), 'modo' => $config['modo_anual']] : null,
            'asignaturas' => $rows->values(), 'areas' => $areas,
            'indicadores' => app(IndicatorBulletinService::class)->forEnrollment($enrollment, $periods, $rows->values()),
            'advertencias' => $curriculum->keys()->diff($subjects->pluck('materia_id'))->isNotEmpty() ? ['Hay asignaturas del currículo sin asignación para este grupo; este informe no está completo.'] : [],
        ];
        $visualScale = app(EscalaVisualService::class)->forGroup($enrollment->grupo);
        if ($visualScale) {
            $visual = app(EscalaVisualService::class);
            $report['escala_visual'] = $visual->present($visualScale);
            $decorateItem = function (array $item) use ($visual, $visualScale): array {
                $item['periodos'] = array_map(
                    fn (array $periodResult) => $visual->decorate($periodResult, $visualScale->opciones),
                    $item['periodos'],
                );
                $item['anual'] = $visual->decorate($item['anual'], $visualScale->opciones);

                return $item;
            };
            $report['asignaturas'] = $report['asignaturas']->map($decorateItem);
            $report['areas'] = array_map($decorateItem, $report['areas']);
        }

        return $report;
    }

    /** Failure flags for one catalog page, using the bulletin's calculations with shared group reads. */
    public function failedEnrollmentIds(Collection $enrollments): array
    {
        $failed = [];
        foreach ($enrollments->groupBy(fn (Matricula $row) => $row->ano_lectivo_id.':'.$row->grupo_id) as $groupRows) {
            $first = $groupRows->first();
            $year = AnoLectivo::findOrFail($first->ano_lectivo_id);
            $config = app(SieeConfiguration::class)->resolve($year);
            $periods = Periodo::where('ano_lectivo_id', $year->id)->orderBy('orden')->get();
            $method = $config['usar_areas']
                ? MetodoAprobacion::find($config['metodo_id']) : null;
            $annualManuals = $config['modo_anual'] === 'MANUAL'
                ? DB::table('resultados_manuales_anuales')->whereIn('matricula_id', $groupRows->pluck('id'))->get()
                    ->keyBy(fn ($item) => $item->matricula_id.':'.($item->materia_id !== null ? 'materia:'.$item->materia_id : 'area:'.$item->area_id))
                : collect();
            if ($config['modo_anual'] === 'MANUAL' && $method?->ambito === MetodoAprobacion::AMBITO_AREA
                && $config['modo_area'] !== 'MANUAL') {
                foreach ($annualManuals as $key => $manual) {
                    if ($manual->area_id === null || $manual->estado !== 'vigente' || $manual->valor === null) {
                        continue;
                    }
                    $result = $this->calculate(['mode' => 'MANUAL', 'manual' => (string) $manual->valor], $config);
                    if ($result['estado'] === 'calculado' && ! $result['aprobado']) {
                        $failed[$manual->matricula_id] = true;
                    }
                }
            }
            if ($config['usar_areas'] && $config['modo_area'] === 'MANUAL'
                && $method?->ambito === MetodoAprobacion::AMBITO_AREA) {
                $areaIds = DB::table('materias_curriculares')->where('ano_lectivo_id', $year->id)
                    ->where('grado_id', $first->grupo->grado_id)->whereNotNull('area_id')
                    ->distinct()->pluck('area_id');
                $manuals = DB::table('resultados_manuales_area')->whereIn('matricula_id', $groupRows->pluck('id'))
                    ->whereIn('area_id', $areaIds)->whereIn('periodo_id', $periods->modelKeys())
                    ->get()->keyBy(fn ($item) => $item->matricula_id.':'.$item->area_id.':'.$item->periodo_id);
                $visualScale = app(EscalaVisualService::class)->forGroup($first->grupo);
                $visual = app(EscalaVisualService::class);
                foreach ($groupRows as $enrollment) {
                    foreach ($areaIds as $areaId) {
                        $results = $periods->map(fn (Periodo $period) => $this->manualAreaResult(
                            $manuals->get($enrollment->id.':'.$areaId.':'.$period->id), $config))->all();
                        $annual = $this->annual($results, $periods, $year, $config,
                            $annualManuals->get($enrollment->id.':area:'.$areaId));
                        foreach ([...$results, $annual] as $result) {
                            $shown = $visualScale ? $visual->decorate($result, $visualScale->opciones) : $result;
                            if ($shown['estado'] === 'calculado' && ! $shown['aprobado']) {
                                $failed[$enrollment->id] = true;
                                break 2;
                            }
                        }
                    }
                }

                continue;
            }
            $assignments = AsignacionDocente::where('ano_lectivo_id', $year->id)
                ->where('grupo_id', $first->grupo_id)->get();
            if ($assignments->isEmpty()) {
                continue;
            }
            $components = ComponenteEvaluacion::with('actividades')
                ->whereIn('asignacion_id', $assignments->modelKeys())
                ->whereIn('periodo_id', $periods->modelKeys())->get()
                ->groupBy(fn (ComponenteEvaluacion $item) => $item->asignacion_id.':'.$item->periodo_id);
            $activityIds = $components->flatten(1)->flatMap(fn (ComponenteEvaluacion $item) => $item->actividades->modelKeys());
            $grades = Calificacion::whereIn('matricula_id', $groupRows->pluck('id'))
                ->whereIn('actividad_id', $activityIds)->get()->groupBy('matricula_id');
            $componentManuals = $this->componentManuals($components->flatten(1)->pluck('id')->all(), $groupRows->pluck('id'));
            $manualResults = $config['modo_asignatura'] === 'MANUAL'
                ? DB::table('resultados_manuales_materia')->whereIn('matricula_id', $groupRows->pluck('id'))
                    ->whereIn('asignacion_id', $assignments->modelKeys())->whereIn('periodo_id', $periods->modelKeys())
                    ->get()->keyBy(fn ($item) => $item->matricula_id.':'.$item->asignacion_id.':'.$item->periodo_id)
                : collect();
            $recoveries = RecuperacionAcademica::whereIn('matricula_id', $groupRows->pluck('id'))
                ->where('ano_lectivo_id', $year->id)
                ->whereIn('asignacion_id', $assignments->modelKeys())
                ->whereIn('estado', ['aprobada', 'no_aprobada'])->get()->groupBy('matricula_id');
            $periodConfigs = $periods->mapWithKeys(fn (Periodo $period) => [
                $period->id => $this->periodConfig($config, $period),
            ]);
            $visualScale = app(EscalaVisualService::class)->forGroup($first->grupo);
            $visual = app(EscalaVisualService::class);

            $external = RecognizedPeriodGrades::forEnrollments($groupRows->pluck('id'));
            foreach ($groupRows as $enrollment) {
                $studentGrades = ($grades->get($enrollment->id) ?? collect())->keyBy('actividad_id');
                $studentComponentManuals = $componentManuals->get($enrollment->id, collect());
                $studentRecoveries = ($recoveries->get($enrollment->id) ?? collect())
                    ->keyBy(fn (RecuperacionAcademica $item) => $item->asignacion_id.':'.$item->alcance);
                foreach ($assignments as $assignment) {
                    $results = [];
                    foreach ($periods as $period) {
                        $original = $external->get($enrollment->id, $assignment->materia_id, $period->id)
                            ?? $this->resultFromLoaded($components->get($assignment->id.':'.$period->id, collect()),
                                $studentGrades, $periodConfigs[$period->id],
                                $manualResults->get($enrollment->id.':'.$assignment->id.':'.$period->id), $studentComponentManuals);
                        $result = $this->applyRecovery($original,
                            $studentRecoveries->get($assignment->id.':periodo:'.$period->id), $config);
                        $results[] = ['periodo_id' => $period->id, ...$result];
                        $shown = $visualScale ? $visual->decorate($result, $visualScale->opciones) : $result;
                        if ($shown['estado'] === 'calculado' && ! $shown['aprobado']) {
                            $failed[$enrollment->id] = true;
                            break 2;
                        }
                    }
                    $annual = $this->applyRecovery($this->annual($results, $periods, $year, $config,
                        $annualManuals->get($enrollment->id.':materia:'.$assignment->materia_id)),
                        $studentRecoveries->get($assignment->id.':anual'), $config);
                    $shownAnnual = $visualScale ? $visual->decorate($annual, $visualScale->opciones) : $annual;
                    if ($shownAnnual['estado'] === 'calculado' && ! $shownAnnual['aprobado']) {
                        $failed[$enrollment->id] = true;
                        break;
                    }
                }
            }
        }

        return array_keys($failed);
    }

    private function annual(array $results, $periods, AnoLectivo $year, array $config, ?object $manual = null): array
    {
        if ($periods->count() !== $year->num_periodos) {
            return ['estado' => 'pendiente', 'motivo' => 'Faltan períodos por configurar.'];
        }
        if ($config['modo_anual'] === 'MANUAL') {
            if (count($results) !== $year->num_periodos || collect($results)->contains(
                fn ($result) => ($result['estado'] ?? null) !== 'calculado')) {
                return ['estado' => 'pendiente', 'motivo' => 'Faltan resultados de períodos reales para la definitiva anual.'];
            }
            if (! $manual || $manual->estado !== 'vigente' || $manual->valor === null) {
                return ['estado' => 'pendiente', 'motivo' => 'Falta registrar la definitiva manual anual.',
                    'origen' => 'manual', 'manual_version' => (int) ($manual->version ?? 0)];
            }

            return [...$this->calculate(['mode' => 'MANUAL', 'manual' => (string) $manual->valor], $config),
                'origen' => 'manual', 'manual_version' => (int) $manual->version,
                'manual_actualizado_en' => $manual->updated_at];
        }
        $inputs = $periods->map(fn ($period, $index) => ['reference' => 'periodo:'.$period->id, 'weight' => $period->peso, 'value' => $results[$index]['exact_value'] ?? null])->all();

        return $this->calculate(['mode' => $config['modo_anual'], 'inputs' => $inputs], $config);
    }

    private function applyRecovery(array $original, ?RecuperacionAcademica $recovery, array $config): array
    {
        if (! $recovery || ($recovery->fuente_origen !== null && $recovery->fuente_origen !== AcademicRecoveryService::source($original))) {
            return $original;
        }
        if (($original['exact_value'] ?? null) !== $recovery->valor_original_exacto) {
            return ['estado' => 'pendiente',
                'motivo' => 'La nota original cambió después de la recuperación; requiere revisión.',
                'resultado_original' => $original];
        }
        $effective = app(GradeCalculationService::class)->result(
            ['mode' => 'MANUAL', 'manual' => $recovery->valor_efectivo_exacto], $config);

        return ['estado' => 'calculado', ...$effective,
            'origen' => 'recuperacion', 'resultado_original' => $original,
            'nota_recuperacion' => $recovery->nota_recuperacion,
            'politica_recuperacion' => $recovery->politica,
            'recuperacion_token' => OpaqueUrlToken::for('recuperacion-academica', $recovery->id)];
    }
}
