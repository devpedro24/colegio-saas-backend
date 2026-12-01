<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Academico\Matricula;
use App\Models\User;
use App\Services\Ingreso\CertifiedExternalGrades;
use App\Services\Ingreso\EntryAssessments;
use App\Services\Ingreso\GradeTransferResults;
use App\Support\Realtime\RealtimeChanges;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AcademicResultNotifications
{
    public const EQUIVALENCE = 'academic.equivalence.recognized';
    public const CERTIFICATE = 'academic.certificate.recognized';
    public const CERTIFICATE_RECTIFIED = 'academic.certificate.rectified';
    public const SOURCE_CHOSEN = 'academic.grade.source.chosen';
    public const GROUP_CHANGED = 'enrollment.group.changed';
    public const ASSESSMENT = 'academic.assessment.approved';
    public const ASSESSMENT_RECTIFIED = 'academic.assessment.rectified';

    /** Persist the notice in the transaction that records the decision. */
    public static function publish(Matricula $enrollment, string $event, int $sourceId, string $decisionKey): void
    {
        $column = match ($event) {
            self::EQUIVALENCE => 'resultado_traslado_id',
            self::GROUP_CHANGED => 'movimiento_id',
            self::CERTIFICATE, self::CERTIFICATE_RECTIFIED, self::SOURCE_CHOSEN => 'definitiva_externa_id',
            self::ASSESSMENT, self::ASSESSMENT_RECTIFIED => 'valoracion_ingreso_id',
        };
        DB::table('user_notification_updates')->insert([
            'url_token' => Str::random(24), 'user_id' => $enrollment->estudiante_id, $column => $sourceId,
            'event' => $event, 'deduplication_key' => $decisionKey, 'created_at' => now('UTC'),
        ]);
        app(RealtimeChanges::class)->record((string) tenant()->getTenantKey(), 'enrollment-intake');
    }

    public static function readable(User $student): Builder
    {
        $own = Matricula::conAccesoEstudiantil()->where('estudiante_id', $student->id)->pluck('id');
        // A later group movement may carry the original equivalence into the current result.
        $equivalences = GradeTransferResults::active($own)
            ->join(GradeTransferResults::TABLE.' as original', fn ($join) => $join
                ->whereRaw("original.token = t.resultado->'equivalencia_interna'->>'traslado'"))
            ->join('user_notification_updates as n', 'n.resultado_traslado_id', '=', 'original.id')
            ->where('n.user_id', $student->id)
            ->select('n.url_token as notice_token', 'm.matricula_id', 't.materia_id', 't.periodo_id', 'e.ano_lectivo_id')
            ->selectRaw("t.resultado->'equivalencia_interna'->>'origen' as origen,
                t.resultado->'equivalencia_interna'->>'destino' as destino, t.resultado->'equivalencia_interna'->>'periodo' as periodo");
        $approved = fn (string $table, string $sourceColumn) => DB::table($table.' as a')
            ->join('user_notification_updates as n', 'n.'.$sourceColumn, '=', 'a.id')
            ->join('materias as s', 's.id', '=', 'a.materia_id')->join('periodos as p', 'p.id', '=', 'a.periodo_id')
            ->where('n.user_id', $student->id)->whereIn('a.matricula_id', $own)
            ->whereNotNull('a.aprobado_en')->whereNotNull('a.decision')
            ->select('n.url_token', 'a.matricula_id', 'a.materia_id', 'a.periodo_id', 'p.ano_lectivo_id');
        $assessments = $approved(EntryAssessments::TABLE, 'valoracion_ingreso_id')
            ->selectRaw("'' as origen, s.nombre as destino, p.nombre as periodo");
        $certificates = $approved(CertifiedExternalGrades::RESULTS, 'definitiva_externa_id')
            ->leftJoin(CertifiedExternalGrades::RESULTS.' as area', 'area.id', '=', 'a.origen_area_id')
            ->selectRaw("CASE WHEN n.event = ? THEN '' ELSE COALESCE(area.materia_origen, a.materia_origen) END as origen,
                s.nombre as destino, p.nombre as periodo", [self::SOURCE_CHOSEN]);

        return $equivalences->unionAll($assessments)->unionAll($certificates);
    }
}
