<?php

declare(strict_types=1);

namespace App\Services\Ingreso;

use App\Models\Academico\AnoLectivo;
use App\Models\Academico\Area;
use App\Models\Academico\DatosInstitucionales;
use App\Models\Academico\Materia;
use App\Models\Academico\Matricula;
use App\Models\Academico\MetodoAprobacion;
use App\Models\Academico\PromocionAcademica;
use App\Models\User;
use App\Services\SieeConfiguration;
use App\Support\Audit\AuditLogger;
use App\Support\Storage\ReadableStorageName;
use App\Support\Storage\StorageService;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FinalGradeCertificates
{
    public const TABLE = 'matricula_certificados_finales';
    public const ISSUE = 'academico.matriculas.emitir_certificado_final';

    public static function number(int $serial): string
    {
        return sprintf('CF-%06d', $serial);
    }

    private function decision(Matricula $enrollment): ?PromocionAcademica
    {
        return PromocionAcademica::where('matricula_id', $enrollment->id)
            ->where('ano_lectivo_id', $enrollment->ano_lectivo_id)->whereNotNull('approved_at')->first();
    }

    public function details(Matricula $enrollment, User $actor): ?array
    {
        if (! $actor->can(self::ISSUE)) {
            return null;
        }
        $decision = $enrollment->estado === 'activa' && $enrollment->anoLectivo?->estaCerrado() ? $this->decision($enrollment) : null;
        $records = DB::table(self::TABLE)->where('matricula_id', $enrollment->id)->orderByDesc('consecutivo')
            ->get(['token', 'consecutivo', 'version_decision', 'grado', 'grupo', 'fecha_expedicion', 'firmante']);
        return [
            'puede_emitir' => $decision && ! empty($decision->insumos['resultados']) && ! $records->contains('version_decision', $decision->version),
            'version' => $decision?->version, 'firmante' => $actor->name,
            'emitidas' => $records->map(fn ($r) => [
                'token' => $r->token, 'numero' => self::number($r->consecutivo), 'grado' => $r->grado, 'grupo' => $r->grupo,
                'fecha_expedicion' => $r->fecha_expedicion, 'firmante' => $r->firmante,
            ])->all(),
        ];
    }

    /** The reviewed decision stores exact annual values, including certified grades and recoveries. */
    private function grades(PromocionAcademica $decision): array
    {
        $source = $decision->insumos;
        $scope = $source['ambito'] ?? null;
        abort_unless(in_array($scope, [MetodoAprobacion::AMBITO_AREA, MetodoAprobacion::AMBITO_MATERIA,
            MetodoAprobacion::AMBITO_PROMEDIO_GENERAL], true) && ! empty($source['resultados']), 422,
            'El cierre aprobado carece de definitivas anuales certificables.');
        $results = collect($source['resultados']);
        $catalog = $scope === MetodoAprobacion::AMBITO_AREA ? Area::withTrashed() : Materia::withTrashed();
        $names = $catalog->where('ano_lectivo_id', $decision->ano_lectivo_id)->whereIn('id', $results->pluck('id'))->pluck('nombre', 'id');
        abort_unless($names->count() === $results->count(), 422, 'Revisa los nombres de las áreas o asignaturas del cierre.');
        return $results->map(function ($row) use ($names) {
            abort_unless(isset($row['nota']) && $row['nota'] !== '', 422, 'Hay una definitiva anual pendiente.');
            $value = BigRational::of($row['nota'])->toScale(SieeConfiguration::RESULT_DECIMALS, RoundingMode::HalfDown);
            return ['nombre' => $names[$row['id']], 'valor' => (string) $value];
        })->sortBy('nombre')->values()->all();
    }

    public function issue(Matricula $candidate, User $actor, int $expectedVersion): void
    {
        abort_unless($actor->can(self::ISSUE), 403);
        DB::transaction(function () use ($candidate, $actor, $expectedVersion) {
            $year = AnoLectivo::sharedLock()->findOrFail($candidate->ano_lectivo_id);
            abort_unless($year->estaCerrado(), 422, 'Cierra el año lectivo antes de emitir el certificado final.');
            $enrollment = Matricula::lockForUpdate()->findOrFail($candidate->id);
            abort_unless($enrollment->estado === 'activa', 422, 'La matrícula debe haber participado en el cierre anual.');
            $decision = $this->decision($enrollment);
            abort_unless($decision, 422, 'La matrícula requiere una decisión anual aprobada.');
            abort_unless($decision->version === $expectedVersion, 409, 'El cierre cambió. Revisa la ficha antes de emitir el certificado.');
            $basis = ['matricula_id' => $enrollment->id, 'version_decision' => $decision->version];
            if (DB::table(self::TABLE)->where($basis)->exists()) {
                return;
            }

            $grades = $this->grades($decision);
            $scope = $decision->insumos['ambito'];
            $school = DatosInstitucionales::query()->value('nombre') ?: tenant('name');
            $student = $enrollment->estudiante->name;
            $placement = $enrollment->grupo()->withTrashed()->with(['grado' => fn ($q) => $q->withTrashed()])->firstOrFail();
            $grade = $placement->grado->nombre;
            $group = $placement->nombre;
            $signer = $actor->name;
            $today = now(tenant()->zonaHorariaInstitucional());
            $verification = CertificateVerification::create();
            $token = Str::random(24);
            $serial = DB::table(self::TABLE)->insertGetId([...$basis, 'token' => $token, 'huella_decision' => $decision->huella,
                'ambito' => $scope, 'definitivas' => json_encode($grades, JSON_THROW_ON_ERROR), 'colegio' => $school,
                'estudiante' => $student, 'ano' => $year->nombre, 'grado' => $grade, 'grupo' => $group, 'firmante' => $signer,
                'firmante_id' => $actor->id, 'fecha_expedicion' => $today->toDateString(),
                'codigo_verificacion_hash' => $verification['hash']], 'consecutivo');
            $number = self::number($serial);
            $bytes = CertificateArchive::render('pdf.final-grade-certificate', [
                ...compact('school', 'student', 'grade', 'group', 'signer', 'grades', 'scope', 'verification', 'number'),
                'year' => $year->nombre, 'issueDate' => $today->format('d/m/Y'),
            ]);
            $path = StorageService::tenantFolder(tenant()).'/anos-lectivos/'.ReadableStorageName::segment($year->nombre)
                .'/matriculas/certificados-finales/'.$number.'.pdf';
            CertificateArchive::save($path, $bytes);
            $hash = hash('sha256', $bytes);
            DB::table(self::TABLE)->where('consecutivo', $serial)->update(['pdf_path' => $path, 'pdf_sha256' => $hash]);
            AuditLogger::tenant($actor, 'CREATE', 'certificado_final_notas', $token, null,
                ['numero' => $number, 'version_decision' => $decision->version, 'firmante' => $signer, 'sha256' => $hash]);
        });
    }

    public function download(Matricula $enrollment, string $token, User $actor)
    {
        abort_unless($actor->can(self::ISSUE), 403);
        $record = DB::table(self::TABLE)->where('matricula_id', $enrollment->id)->where('token', $token)->firstOrFail();
        $number = self::number($record->consecutivo);
        return CertificateArchive::download($record, $number, 'certificado-'.$number.'.pdf', 'certificado_final_notas', $actor);
    }
}
