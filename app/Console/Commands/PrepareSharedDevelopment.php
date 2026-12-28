<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class PrepareSharedDevelopment extends Command
{
    protected $signature = 'desarrollo:preparar-compartido';

    protected $description = 'Verifica Neon y aplica en serie las migraciones de desarrollo compartido';

    public function handle(): int
    {
        $db = config('database.connections.pgsql');
        $files = config('filesystems.disks.tenant');
        $filesHost = parse_url((string) ($files['endpoint'] ?? ''), PHP_URL_HOST);
        if (! app()->environment('compartido') || config('database.default') !== 'pgsql'
            || ! str_ends_with((string) $db['host'], '.neon.tech')
            || str_contains((string) $db['host'], '-pooler')
            || ! in_array($db['sslmode'], ['require', 'verify-ca', 'verify-full'], true)
            || ! empty($db['url']) || $files['driver'] !== 's3' || config('storage.disk') !== 'tenant'
            || parse_url((string) $files['endpoint'], PHP_URL_SCHEME) !== 'https'
            || ! str_ends_with((string) $filesHost, '.neon.tech')
            || empty($db['database']) || empty($db['username']) || empty($db['password'])
            || empty($files['bucket']) || empty($files['key']) || empty($files['secret'])
            || ! config('app.key')) {
            $this->error('Completa .env.compartido con la conexión directa y el almacén privado de Neon.');

            return self::FAILURE;
        }

        try {
            // Verify this bucket before applying any database change.
            Storage::disk('tenant')->getClient()->listObjectsV2(['Bucket' => $files['bucket'], 'MaxKeys' => 1]);
            $pdo = DB::connection('pgsql')->getPdo();
        } catch (\Throwable) {
            $this->error('La conexión con PostgreSQL o el almacén privado de Neon falló. Revisa .env.compartido.');

            return self::FAILURE;
        }

        // A PostgreSQL session lock works before Laravel has created its cache tables.
        $this->info('Aplicando migraciones pendientes de Neon…');
        $pdo->query("SELECT pg_advisory_lock(hashtext('campus-girgit:desarrollo:esquema'))")->closeCursor();
        try {
            $result = $this->call('migrate', ['--force' => true]);
            if ($result !== self::SUCCESS) {
                return $result;
            }

            // Provisioning creates and migrates its own database before publishing the school.
            $schools = Tenant::query()->where('status', '!=', Tenant::STATUS_PROVISIONING)->get(['id', 'slug']);
            if ($schools->isEmpty()) {
                return self::SUCCESS;
            }
            $result = $this->call('tenants:migrate', ['--force' => true, '--tenants' => $schools->modelKeys()]);
            if ($result !== self::SUCCESS) {
                return $result;
            }
            foreach ($schools as $school) {
                $result = $this->call('academico:sincronizar-periodos', ['--tenant' => $school->slug]);
                if ($result !== self::SUCCESS) {
                    return $result;
                }
            }

            return self::SUCCESS;
        } finally {
            $pdo->query("SELECT pg_advisory_unlock(hashtext('campus-girgit:desarrollo:esquema'))")->closeCursor();
        }
    }
}
