<?php

declare(strict_types=1);

namespace App\Services\Ingreso;

use App\Models\User;
use App\Support\Audit\AuditLogger;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class CertificateArchive
{
    public static function render(string $view, array $fields): string
    {
        $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false,
            'isJavascriptEnabled' => false, 'defaultFont' => 'DejaVu Sans']));
        $pdf->setPaper('A4');
        $pdf->loadHtml(view($view, $fields)->render(), 'UTF-8');
        $pdf->render();
        return $pdf->output();
    }

    public static function download(object $record, string $number, string $filename, string $resource, User $actor)
    {
        $bytes = self::read($record->pdf_path, $record->pdf_sha256);
        AuditLogger::tenant($actor, 'READ', $resource, $record->token, null, ['numero' => $number]);
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public static function save(string $path, string $pdf): void
    {
        $disk = Storage::disk('tenant');
        abort_if($disk->exists($path), 409, 'El archivo de este consecutivo ya existe.');
        DB::afterRollBack(fn () => $disk->delete($path));
        abort_unless($disk->put($path, $pdf), 500, 'No se pudo guardar la constancia.');
    }

    public static function read(string $path, string $hash): string
    {
        $bytes = Storage::disk('tenant')->get($path);
        abort_unless($bytes !== null && hash_equals($hash, hash('sha256', $bytes)), 409,
            'La constancia archivada no está disponible para descarga.');
        return $bytes;
    }
}
