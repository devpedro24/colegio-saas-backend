<?php

declare(strict_types=1);

namespace App\Support\Storage;

use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

final class DiskFile
{
    public static function respond(
        string $diskName, string $path, array $headers = [], ?string $downloadAs = null
    ): BinaryFileResponse {
        $disk = Storage::disk($diskName);
        $temporary = ! ($disk->getAdapter() instanceof LocalFilesystemAdapter);
        $file = $temporary ? self::stage($disk, $path) : $disk->path($path);

        try {
            $response = $downloadAs === null
                ? response()->file($file, $headers)
                : response()->download($file, $downloadAs, $headers);

            return $response->deleteFileAfterSend($temporary);
        } catch (Throwable $error) {
            if ($temporary) {
                @unlink($file);
            }
            throw $error;
        }
    }

    public static function usingLocalPath(string $diskName, string $path, Closure $read): mixed
    {
        $disk = Storage::disk($diskName);
        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            return $read($disk->path($path));
        }
        $temporary = self::stage($disk, $path);
        try {
            return $read($temporary);
        } finally {
            @unlink($temporary);
        }
    }

    public static function sha256(string $diskName, string $path): string
    {
        $stream = Storage::disk($diskName)->readStream($path);
        if (! is_resource($stream)) {
            throw new RuntimeException('No se pudo leer el archivo almacenado.');
        }
        try {
            $hash = hash_init('sha256');
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private static function stage(FilesystemAdapter $disk, string $path): string
    {
        $input = $disk->readStream($path);
        abort_unless(is_resource($input), 404, 'Archivo no encontrado.');
        $temporary = false;
        try {
            $temporary = tempnam(sys_get_temp_dir(), 'girgit-');
            $output = $temporary !== false ? fopen($temporary, 'wb') : false;
            if ($output === false) {
                throw new RuntimeException('No se pudo preparar la lectura del archivo.');
            }
            try {
                if (stream_copy_to_stream($input, $output) === false) {
                    throw new RuntimeException('No se pudo leer el archivo completo.');
                }
            } finally {
                fclose($output);
            }

            return $temporary;
        } catch (Throwable $error) {
            if (is_string($temporary)) {
                @unlink($temporary);
            }
            throw $error;
        } finally {
            fclose($input);
        }
    }
}
