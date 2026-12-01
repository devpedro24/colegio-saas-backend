<?php

declare(strict_types=1);

namespace App\Services\Ingreso;

use App\Models\Academico\AnoLectivo;
use App\Models\Academico\DatosInstitucionales;
use App\Models\Academico\Matricula;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Storage\ReadableStorageName;
use App\Support\Storage\StorageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StudyCertificates
{
    public const TABLE = 'matricula_constancias_estudio';
    public const ISSUE = 'academico.matriculas.emitir_constancia_estudio';

    public static function number(int $serial): string
    {
        return sprintf('CE-%06d', $serial);
    }

    private function eligible(Matricula $enrollment): bool
    {
        return $enrollment->estado === 'activa' && $enrollment->estudiante && $enrollment->estudiante->status !== 'egresado'
            && in_array($enrollment->anoLectivo?->estado, [AnoLectivo::ESTADO_PLANIFICADO, AnoLectivo::ESTADO_EN_CURSO], true)
            && $enrollment->grupo?->ano_lectivo_id === $enrollment->ano_lectivo_id && $enrollment->grupo?->grado !== null;
    }

    public function details(Matricula $enrollment, User $actor, int $version): ?array
    {
        if (! $actor->can(self::ISSUE)) {
            return null;
        }
        $records = DB::table(self::TABLE)->where('matricula_id', $enrollment->id)->orderByDesc('consecutivo')->get();
        return [
            'puede_emitir' => $this->eligible($enrollment) && ! $records->contains('version_trayectoria', $version),
            'firmante' => $actor->name,
            'emitidas' => $records->map(fn ($r) => [
                'token' => $r->token, 'numero' => self::number($r->consecutivo), 'grado' => $r->grado, 'grupo' => $r->grupo,
                'fecha_expedicion' => $r->fecha_expedicion, 'firmante' => $r->firmante,
            ])->all(),
        ];
    }

    public function issue(Matricula $candidate, User $actor, int $expectedVersion): void
    {
        abort_unless($actor->can(self::ISSUE), 403);
        DB::transaction(function () use ($candidate, $actor, $expectedVersion) {
            // Match the lock order used by placement changes and school-year closure.
            $academicYear = AnoLectivo::sharedLock()->findOrFail($candidate->ano_lectivo_id);
            $enrollment = Matricula::lockForUpdate()->findOrFail($candidate->id);
            $enrollment->setRelation('anoLectivo', $academicYear)->load(['grupo.grado', 'estudiante']);
            abort_unless($this->eligible($enrollment), 422, 'Se requiere matrícula activa con grupo confirmado en un año en preparación o en curso.');
            $version = (int) DB::table('matricula_movimientos')->where('matricula_id', $enrollment->id)->max('version');
            abort_unless($expectedVersion === $version, 409, 'El grado o grupo cambió. Revisa la ficha antes de emitir la constancia.');
            $placement = ['matricula_id' => $enrollment->id, 'version_trayectoria' => $version];
            if (DB::table(self::TABLE)->where($placement)->exists()) {
                return;
            }
            $school = DatosInstitucionales::query()->value('nombre') ?: tenant('name');
            $student = $enrollment->estudiante->name;
            $year = $enrollment->anoLectivo->nombre;
            $grade = $enrollment->grupo->grado->nombre;
            $group = $enrollment->grupo->nombre;
            $signer = $actor->name;
            $today = now(tenant()->zonaHorariaInstitucional());
            $issueDate = $today->format('d/m/Y');
            $verification = CertificateVerification::create();
            $token = Str::random(24);
            $serial = DB::table(self::TABLE)->insertGetId([...$placement, 'token' => $token, 'colegio' => $school,
                'estudiante' => $student, 'ano' => $year, 'grado' => $grade, 'grupo' => $group, 'firmante' => $signer,
                'firmante_id' => $actor->id, 'fecha_expedicion' => $today->toDateString(),
                'codigo_verificacion_hash' => $verification['hash']], 'consecutivo');
            $number = self::number($serial);
            $bytes = CertificateArchive::render('pdf.study-certificate', compact('school', 'student', 'year', 'grade', 'group',
                'signer', 'issueDate', 'verification', 'number'));
            $path = StorageService::tenantFolder(tenant()).'/anos-lectivos/'.ReadableStorageName::segment($year).'/matriculas/constancias-estudio/'.$number.'.pdf';
            CertificateArchive::save($path, $bytes);
            $hash = hash('sha256', $bytes);
            DB::table(self::TABLE)->where('consecutivo', $serial)->update(['pdf_path' => $path, 'pdf_sha256' => $hash]);
            AuditLogger::tenant($actor, 'CREATE', 'constancia_estudio', $token, null,
                ['numero' => $number, 'grado' => $grade, 'grupo' => $group, 'firmante' => $signer, 'sha256' => $hash]);
        });
    }

    public function download(Matricula $enrollment, string $token, User $actor)
    {
        abort_unless($actor->can(self::ISSUE), 403);
        $record = DB::table(self::TABLE)->where('matricula_id', $enrollment->id)->where('token', $token)->firstOrFail();
        $number = self::number($record->consecutivo);
        return CertificateArchive::download($record, $number, 'constancia-'.$number.'.pdf', 'constancia_estudio', $actor);
    }
}
