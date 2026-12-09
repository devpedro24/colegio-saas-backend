<?php

declare(strict_types=1);

namespace App\Services\Ingreso;

use App\Models\Academico\Grupo;
use App\Models\Academico\Matricula;
use App\Models\User;
use App\Services\AcademicResultNotifications;
use App\Services\EscalaVisualService;
use App\Support\Audit\AuditLogger;
use App\Support\OpaqueUrlToken;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class InternalEquivalences
{
    public const APPROVE = 'academico.matriculas.reconocer_equivalencias_internas';

    public function __construct(private EnrollmentGradeContext $context, private GradeTransferResults $transfers) {}

    public function details(Matricula $student): array
    {
        $history = DB::table(GradeTransferResults::TABLE.' as t')->join('matricula_movimientos as m', 'm.id', '=', 't.movimiento_id')
            ->where('m.matricula_id', $student->id)->whereRaw("t.resultado->'equivalencia_interna'->>'traslado' = t.token")
            ->orderByDesc('m.version')->orderBy('t.periodo_id')->pluck('t.resultado')
            ->map(fn ($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR)['equivalencia_interna']);
        $targets = [];
        if ($student->estado === 'activa' && !$student->anoLectivo->estaCerrado()) {
            foreach ($this->options($student) as [$slot, $sources]) {
                $targets[] = ['token' => $slot->token, 'materia' => $slot->destino, 'periodo' => $slot->periodo,
                    'origenes' => $sources->map(fn ($s) => Arr::only($s, ['token', 'nombre', 'valor', 'huella']))->values()];
            }
        }
        return ['destinos' => $targets, 'historial' => $history];
    }

    /** Only subjects absent from the destination curriculum can supply an additional final. */
    private function options(Matricula $student, ?string $target = null): array
    {
        $curriculum = DB::table('materias_curriculares')->where('grado_id', $student->grupo->grado_id)
            ->where('ano_lectivo_id', $student->ano_lectivo_id)->pluck('materia_id');
        $slots = GradeTransferResults::active([$student->id])->join('materias as d', 'd.id', '=', 't.materia_id')
            ->join('periodos as p', 'p.id', '=', 't.periodo_id')->join('grupos as g', 'g.id', '=', 't.grupo_origen_id')
            ->whereIn('d.id', $curriculum)->where('d.estado', 'activo')->where('g.grado_id', '<>', $student->grupo->grado_id)
            ->where('p.estado', 'cerrado')->whereColumn('p.fecha_fin', '<', 'm.fecha_efectiva')->whereNull('t.resultado')
            ->when($target !== null, fn ($q) => $q->where('t.token', $target))
            ->addSelect('d.nombre as destino', 'p.nombre as periodo')->orderBy('p.orden')->orderBy('d.nombre');
        // A destination already under review or carrying local grades has its own resolution process.
        $occupied = app(EntryAssessments::class)->priorGrades($student);
        foreach ([EntryAssessments::TABLE, CertifiedExternalGrades::RESULTS, PendingCertificates::TABLE] as $table) {
            $occupied->union(DB::table($table)->where('matricula_id', $student->id)->select('materia_id', 'periodo_id'));
        }
        $occupied->union(SplitPeriodGrades::active([$student->id])->select('materia_id', 'periodo_id'));
        $slots->whereNotExists(fn ($q) => $q->fromSub($occupied, 'busy')->whereColumn('busy.materia_id', 't.materia_id')
            ->whereColumn('busy.periodo_id', 't.periodo_id'));
        $used = GradeTransferResults::active([$student->id])->whereNotNull('t.resultado->equivalencia_interna')->get()
            ->groupBy('periodo_id')->map(fn ($rows) => $rows->map(fn ($r) => json_decode($r->resultado, true)['equivalencia_interna']['origen_token']));
        $reports = [];
        $options = [];
        $destinationSubjects = $curriculum->merge(DB::table('asignaciones_docentes')->where('grupo_id', $student->grupo_id)
            ->where('ano_lectivo_id', $student->ano_lectivo_id)->pluck('materia_id'));
        foreach ($slots->get() as $slot) {
            $reports[$slot->grupo_origen_id] ??= $this->compatibleSubjects($student, $slot->grupo_origen_id)->except($destinationSubjects->all());
            $sources = collect();
            foreach ($reports[$slot->grupo_origen_id] as $id => $subject) {
                $token = OpaqueUrlToken::for('materia', $id);
                $result = collect($subject['periodos'])->firstWhere('periodo_id', $slot->periodo_id);
                if (($result['estado'] ?? null) !== 'calculado' || !isset($result['exact_value']) ||
                    !in_array($result['origen'] ?? null, [null, 'manual', 'recuperacion'], true) || $used->get($slot->periodo_id)?->contains($token)) {
                    continue;
                }
                $grade = Arr::only($result, ['estado', 'exact_value', 'raw_value', 'display_value', 'aprobado', 'calculation_version']);
                $grade['categoria_reconocida'] = $result['valoracion']['nombre'] ?? null;
                $sources->put($token, ['token' => $token, 'nombre' => $subject['nombre'], 'valor' => $grade['display_value'], 'resultado' => $grade,
                    'huella' => hash('sha256', json_encode([$slot->token, $token, $grade], JSON_THROW_ON_ERROR))]);
            }
            if ($sources->isNotEmpty()) {
                $options[$slot->token] = [$slot, $sources];
            }
        }
        return $options;
    }

    private function compatibleSubjects(Matricula $student, int $groupId): Collection
    {
        $group = Grupo::withTrashed()->with(['grado' => fn ($q) => $q->withTrashed(),
            'grado.nivel' => fn ($q) => $q->withTrashed()])->findOrFail($groupId);
        $visual = app(EscalaVisualService::class);
        if ($visual->forGroup($group)?->id !== $visual->forGroup($student->grupo)?->id) {
            return collect();
        }
        return $this->transfers->sourceSubjects($student, $groupId);
    }

    public function approve(Matricula $student, string $target, array $data, User $actor): void
    {
        DB::transaction(function () use ($student, $target, $data, $actor) {
            $locked = $this->context->lockEnrollment($student);
            $row = GradeTransferResults::active([$locked->id])->where('t.token', $target)->firstOrFail();
            if ($row->resultado !== null) {
                $previous = json_decode($row->resultado, true)['equivalencia_interna'] ?? [];
                abort_unless(($previous['traslado'] ?? null) === $target && $previous['origen_token'] === $data['origen_token']
                    && $previous['huella'] === $data['huella'] && $previous['motivo'] === $data['motivo'], 409, 'La definitiva ya está resuelta.');
                return;
            }
            $options = $this->options($locked, $target);
            abort_unless(isset($options[$target]), 409, 'Ya no hay una equivalencia disponible para este destino.');
            [$slot, $sources] = $options[$target];
            $source = $sources->get($data['origen_token']) ?? abort(404);
            abort_unless(hash_equals($source['huella'], $data['huella']), 409, 'La definitiva de origen cambió. Revisa la ficha.');
            $decision = ['traslado' => $target, 'origen_token' => $source['token'], 'origen' => $source['nombre'], 'destino' => $slot->destino,
                'periodo' => $slot->periodo, 'valor' => $source['valor'], 'huella' => $source['huella'], 'motivo' => $data['motivo'],
                'responsable' => $actor->name, 'responsable_token' => OpaqueUrlToken::for('usuario', $actor->id), 'fecha' => now()->toIso8601String()];
            DB::table(GradeTransferResults::TABLE)->where('id', $slot->id)->update(['motivo' => null,
                'resultado' => json_encode([...$source['resultado'], 'equivalencia_interna' => $decision], JSON_THROW_ON_ERROR)]);
            AcademicResultNotifications::publish($locked, AcademicResultNotifications::EQUIVALENCE, $slot->id, $target);
            AuditLogger::tenant($actor, 'APPROVE', 'matricula_equivalencia_interna', (string) $locked->id, null, $decision, $data['motivo']);
        });
    }
}
