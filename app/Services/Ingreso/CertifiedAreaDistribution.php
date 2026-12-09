<?php

declare(strict_types=1);

namespace App\Services\Ingreso;

use App\Models\Academico\Matricula;
use App\Models\Academico\Periodo;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\OpaqueUrlToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CertifiedAreaDistribution
{
    public function __construct(private EnrollmentGradeContext $context, private EnrollmentIntake $intake, private CertifiedExternalGrades $grades) {}

    public function distribute(Matricula $enrollment, string $token, array $data, User $actor): void
    {
        DB::transaction(function () use ($enrollment, $token, $data, $actor) {
            $locked = $this->context->lockEnrollment($enrollment);
            $results = DB::table(CertifiedExternalGrades::RESULTS)->where('matricula_id', $locked->id);
            $source = (clone $results)->where('token', $token)->firstOrFail();
            $subjects = OpaqueUrlToken::ids('materia', $data['materias'], $this->context->subjects($locked));
            abort_unless(count($subjects) === count($data['materias']), 404);
            $period = $this->intake->resolve('periodo', $data['periodo_token'], Periodo::where('ano_lectivo_id', $locked->ano_lectivo_id));
            $certificate = DB::table(CertifiedExternalGrades::CERTIFICATES)->find($source->certificado_id);
            abort_unless($period->fecha_fin->toDateString() < $certificate->fecha_ingreso, 422, 'Selecciona un periodo local anterior al ingreso.');
            if ($source->origen_area_id !== null) {
                $existing = (clone $results)->where('origen_area_id', $source->id)->pluck('materia_id');
                abort_unless($source->origen_area_id === $source->id && $source->periodo_id === $period->id
                    && $existing->count() === count($subjects) && $existing->diff($subjects)->isEmpty(), 409,
                    'El área ya tiene asignadas sus materias y periodo.');
                return;
            }

            $tracking = DB::table(PendingCertificates::TABLE)->where('matricula_id', $locked->id);
            $linked = (clone $tracking)->where('resultado_id', $source->id)->first();
            $proposal = TeacherEquivalences::latest($source);
            $fixedSubject = $source->materia_id ?? $linked?->materia_id;
            $fixedPeriod = $source->periodo_id ?? $linked?->periodo_id;
            if ($proposal) {
                $proposed = $subjects[$proposal['datos']['materia_token']] ?? null;
                abort_unless($proposed && (!$fixedSubject || $fixedSubject === $proposed)
                    && $proposal['datos']['periodo_token'] === $data['periodo_token'], 409, 'Incluye el destino de la propuesta docente.');
                $fixedSubject = $proposed;
            }
            abort_if(($fixedSubject && !in_array($fixedSubject, $subjects, true)) || ($fixedPeriod && $fixedPeriod !== $period->id),
                409, 'Conserva la materia y el periodo ya vinculados al certificado.');
            $rootSubject = $fixedSubject ?? $subjects[$data['materias'][0]];
            foreach ($subjects as $subject) {
                $followUp = $this->grades->availableDestination($source, $subject, $period->id);
                $destination = ['materia_id' => $subject, 'periodo_id' => $period->id, 'origen_area_id' => $source->id];
                if ($subject === $rootSubject) {
                    DB::table(CertifiedExternalGrades::RESULTS)->where('id', $source->id)->update($destination);
                    $resultId = $source->id;
                } else {
                    $resultId = DB::table(CertifiedExternalGrades::RESULTS)->insertGetId([...$destination, 'token' => Str::random(24),
                        'matricula_id' => $locked->id, 'certificado_id' => $source->certificado_id]);
                }
                if ($followUp && $followUp->resultado_id === null && $followUp->certificado_revisado_id === null) {
                    (clone $tracking)->where('id', $followUp->id)->update(['resultado_id' => $resultId]);
                }
            }
            AuditLogger::tenant($actor, 'UPDATE', 'matricula_distribucion_area', (string) $locked->id, null, [
                'resultado' => $source->token, 'area' => $source->materia_origen, 'periodo' => $period->nombre, 'materias' => $data['materias']]);
        });
    }
}
