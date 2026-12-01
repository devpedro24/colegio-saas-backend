<?php

declare(strict_types=1);

namespace App\Services\Ingreso;

use App\Models\Academico\AsignacionDocente;
use App\Models\Academico\Matricula;
use App\Models\User;
use App\Support\AcademicDecimal;
use App\Support\Audit\AuditLogger;
use App\Support\OpaqueUrlToken;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class TeacherEquivalences
{
    public function __construct(private EnrollmentGradeContext $context, private CertifiedExternalGrades $grades) {}

    /** An explicit follow-up identifies the destination even if the original subject has another name. */
    public static function forSubject(Builder $results, AsignacionDocente $assignment): Builder
    {
        $table = CertifiedExternalGrades::RESULTS;
        $linked = DB::table(PendingCertificates::TABLE.' as p')->whereColumn('p.resultado_id', $table.'.id');
        return $results->where(function ($q) use ($linked, $assignment) {
            $q->where('materia_id', $assignment->materia_id)
                ->orWhere(fn ($q) => $q->whereNull('materia_id')->whereExists((clone $linked)->where('p.materia_id', $assignment->materia_id)))
                ->orWhere(fn ($q) => $q->whereNull('materia_id')->whereNotExists($linked)
                    ->whereRaw('LOWER(TRIM(materia_origen)) = LOWER(?)', [trim($assignment->materia->nombre)]));
        });
    }

    private static function history(object $row): array
    {
        return json_decode($row->propuestas ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }

    public static function latest(object $row): ?array
    {
        return Arr::last(self::history($row));
    }

    public static function pending(object $row): array
    {
        return array_filter(self::history($row), static fn ($p) => $p['estado'] === 'pendiente');
    }

    public static function present(object $row, User $actor): array
    {
        return array_map(fn ($proposal) => [
            ...Arr::only($proposal, ['token', 'estado', 'docente', 'fecha', 'materia', 'periodo', 'valor', 'categoria', 'criterio', 'escala',
                'responsable', 'resuelta_en', 'motivo', 'en_comparacion']),
            'propia' => $proposal['docente_token'] === OpaqueUrlToken::for('usuario', $actor->id),
            'materia_token' => $proposal['datos']['materia_token'], 'periodo_token' => $proposal['datos']['periodo_token'],
        ], self::history($row));
    }

    public function propose(Matricula $enrollment, AsignacionDocente $assignment, string $token, array $data, User $actor): void
    {
        DB::transaction(function () use ($enrollment, $assignment, $token, $data, $actor) {
            $locked = $this->context->lockEnrollment($enrollment);
            $current = AsignacionDocente::where('docente_id', $actor->id)->where('grupo_id', $locked->grupo_id)
                ->where('ano_lectivo_id', $locked->ano_lectivo_id)->lockForUpdate()->findOrFail($assignment->id);
            $row = self::forSubject(DB::table(CertifiedExternalGrades::RESULTS)->where('matricula_id', $locked->id), $current)
                ->where('token', $token)->firstOrFail();
            $subject = OpaqueUrlToken::for('materia', $current->materia_id);
            abort_unless($subject === $data['materia_token'], 404);
            $previous = Arr::pull($data, 'anterior_token');
            $data['valor'] = AcademicDecimal::normalize($data['valor'] ?? null);
            $data = array_filter($data, static fn ($value) => $value !== null);
            ksort($data);
            $teacher = OpaqueUrlToken::for('usuario', $actor->id);
            $history = self::history($row);
            $latest = Arr::last($history);
            $priorData = $latest['datos'] ?? [];
            ksort($priorData);
            if ($latest && $latest['docente_token'] === $teacher && $latest['anterior_token'] === $previous && $priorData === $data) {
                return;
            }
            abort_if($row->decision || $previous !== ($latest['token'] ?? null),
                409, 'El resultado ya fue revisado. Actualiza la planilla.');
            $pending = self::pending($row);
            foreach ($pending as $i => $candidate) {
                abort_if($candidate['docente_token'] === $teacher, 409, 'Ya tienes una propuesta pendiente.');
                abort_unless($candidate['datos']['materia_token'] === $subject && $candidate['datos']['periodo_token'] === $data['periodo_token'],
                    409, 'La alternativa debe corresponder a la misma materia y periodo.');
                $history[$i]['en_comparacion'] = true;
            }
            [$decision] = $this->grades->evaluate($locked, $row, $data);
            $proposal = [...Arr::only($decision, ['materia', 'periodo', 'valor', 'categoria', 'criterio']),
                'escala' => Arr::only($decision['siee'], ['nombre', 'minimo', 'maximo', 'version']),
                'token' => Str::random(24), 'estado' => 'pendiente', 'datos' => $data, 'anterior_token' => $previous, 'en_comparacion' => $pending !== [],
                'docente_token' => $teacher, 'docente' => $actor->name, 'fecha' => now()->toIso8601String()];
            $history[] = $proposal;
            $this->save($row, $history);
            AuditLogger::tenant($actor, 'CREATE', 'matricula_propuesta_equivalencia', (string) $locked->id, null,
                ['propuesta' => $proposal['token'], 'resultado' => $token, 'materia' => $decision['materia'],
                    'periodo' => $decision['periodo'], 'valor' => $decision['valor']], $data['criterio']);
        });
    }

    public function decide(Matricula $enrollment, string $result, string $token, array $data, User $actor): void
    {
        DB::transaction(function () use ($enrollment, $result, $token, $data, $actor) {
            $locked = $this->context->lockEnrollment($enrollment);
            $row = DB::table(CertifiedExternalGrades::RESULTS)->where('matricula_id', $locked->id)->where('token', $result)->firstOrFail();
            $history = self::history($row);
            $index = array_search($token, array_column($history, 'token'), true);
            abort_if($index === false, 404);
            $proposal = $history[$index];
            $reviewer = OpaqueUrlToken::for('usuario', $actor->id);
            abort_if(in_array($reviewer, array_column($history, 'docente_token'), true), 403, 'La decisión corresponde a un responsable que no haya propuesto esta equivalencia.');
            $state = $data['decision'];
            $reason = $data['motivo'] ?? null;
            if ($proposal['estado'] !== 'pendiente') {
                abort_unless($proposal['estado'] === $state && $proposal['motivo'] === $reason, 409, 'La propuesta ya tiene una decisión.');
                return;
            }
            if ($state === 'aprobada') {
                abort_if(($proposal['en_comparacion'] ?? false) && blank($reason), 422, 'Escribe el motivo de la elección entre las propuestas.');
                $this->grades->approve($locked, $result, $proposal['datos'], $actor, $token);
            }
            $resolution = ['responsable' => $actor->name,
                'responsable_token' => $reviewer, 'resuelta_en' => now()->toIso8601String(), 'motivo' => $reason];
            $history[$index] = [...$proposal, ...$resolution, 'estado' => $state];
            $alternatives = [];
            if ($state === 'aprobada') {
                foreach ($history as $i => $candidate) {
                    if ($candidate['estado'] === 'pendiente') {
                        $history[$i] = [...$candidate, ...$resolution, 'estado' => 'no_seleccionada'];
                        $alternatives[] = $candidate['token'];
                    }
                }
            }
            $this->save($row, $history);
            AuditLogger::tenant($actor, 'UPDATE', 'matricula_propuesta_equivalencia', (string) $locked->id,
                ['estado' => 'pendiente'], ['propuesta' => $token, 'resultado' => $result, 'estado' => $state,
                    'no_seleccionadas' => $alternatives], $reason ?? $proposal['criterio']);
        });
    }

    private function save(object $row, array $history): void
    {
        DB::table(CertifiedExternalGrades::RESULTS)->where('id', $row->id)->update(['propuestas' => json_encode($history, JSON_THROW_ON_ERROR)]);
    }
}
