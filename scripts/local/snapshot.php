<?php

declare(strict_types=1);

// Herramienta CLI de desarrollo. Los nombres y el manifiesto también quedan cifrados.
use App\Models\Tenant;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli' || count($argv) !== 4) {
    exit(1);
}
$backend = dirname(__DIR__, 2);
$workspace = dirname($backend);
require $backend.'/vendor/autoload.php';

function command(array $args, array $environment = []): void
{
    (new Process($args, null, $environment))->setTimeout(null)->mustRun();
}

function databaseName(string $name): string
{
    if (!preg_match('/^[a-zA-Z0-9_-]{1,63}$/D', $name) || in_array($name, ['postgres', 'template0', 'template1'], true)) {
        throw new RuntimeException('Nombre de base no apto para el traslado.');
    }
    return $name;
}

function addFile(ZipArchive $zip, array &$items, string $file, string $kind, string $name, string $key): void
{
    $entry = (string) count($items);
    $digest = hash_file('sha256', $file);
    if (!$digest || !$zip->addFile($file, $entry) || !$zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $key)) {
        throw new RuntimeException('No se pudo empaquetar un archivo.');
    }
    $items[] = compact('kind', 'name', 'digest');
}

function createSnapshot(string $archive, string $key, string $temp, string $backend, string $workspace): void
{
    $app = require $backend.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $cfg = config('database.connections.'.config('tenancy.database.central_connection'));
    if (!app()->environment('local') || $cfg['driver'] !== 'pgsql' || !in_array($cfg['host'], ['localhost','127.0.0.1','::1'], true)) {
        throw new RuntimeException('Se requiere una instalación local con PostgreSQL.');
    }
    $names = [$cfg['database']];
    foreach (Tenant::cursor() as $tenant) {
        if ($tenant->database()->getUsername() !== null || $tenant->getInternal('db_host') !== null) {
            throw new RuntimeException('Este colegio usa una conexión dedicada. Revise su destino antes de trasladarlo.');
        }
        $names[] = $tenant->database()->getName();
    }
    if (count(array_unique($names)) !== count($names)) {
        throw new RuntimeException('La configuración repite una base de datos.');
    }
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('El respaldo ya existe o no se puede crear.');
    }
    $items = [];
    foreach ($names as $i => $name) {
        $dump = $temp.'/'.$i.'.dump';
        command(['pg_dump', '-w', '-h', $cfg['host'], '-p', (string) $cfg['port'], '-U', $cfg['username'],
            '-Fc', '--no-owner', '--no-acl', '--no-tablespaces', '-f', $dump, databaseName($name)], ['PGPASSWORD' => $cfg['password']]);
        addFile($zip, $items, $dump, 'db', $name, $key);
    }
    addFile($zip, $items, $backend.'/.env', 'file', 'backend/.env', $key);
    $frontEnv = $workspace.'/colegio-saas-frontend/.env.local';
    if (is_file($frontEnv)) {
        addFile($zip, $items, $frontEnv, 'file', 'frontend/.env.local', $key);
    }
    foreach (['storage/app/private','storage/app/public','storage/app/tenants','storage/fonts'] as $folder) {
        if (!is_dir($backend.'/'.$folder)) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($backend.'/'.$folder, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('Revise el enlace simbólico en el almacenamiento.');
            }
            if ($file->isFile() && $file->getFilename() !== '.gitignore') {
                $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($backend) + 1));
                addFile($zip, $items, $file->getPathname(), 'file', 'backend/'.$relative, $key);
            }
        }
    }
    $manifest = json_encode(['version' => 1, 'items' => $items], JSON_THROW_ON_ERROR);
    if (!$zip->addFromString('manifest', $manifest) || !$zip->setEncryptionName('manifest', ZipArchive::EM_AES_256, $key) || !$zip->close()) {
        throw new RuntimeException('No se pudo cerrar el respaldo.');
    }
    echo count($names).' bases y '.(count($items) - count($names))." archivos incluidos.\n";
}

function destination(string $name, string $backend, string $workspace): string
{
    if ($name === 'frontend/.env.local') {
        return $workspace.'/colegio-saas-frontend/.env.local';
    }
    if ($name !== 'backend/.env' && (!preg_match('#^backend/storage/(app/(private|public|tenants)|fonts)/.+#D', $name)
        || preg_match('#(?:^|/)\.{1,2}(?:/|$)|[\\\\:\x00]#', $name))) {
        throw new RuntimeException('Ruta inesperada en el respaldo.');
    }
    return $backend.'/'.substr($name, 8);
}

function restoreDatabase(PDO $db, string $name, string $dump, string $port, string $password): void
{
    $name = databaseName($name);
    // Cada base se publica mediante RENAME tras una restauración completa. El clúster
    // es exclusivo del manifiesto comprobado por el instalador, incluso al reintentar.
    $exists = $db->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
    $exists->execute([$name]);
    if ($exists->fetchColumn()) {
        return;
    }
    $scratch = 'girgit_import_'.bin2hex(random_bytes(8));
    $db->exec('CREATE DATABASE "'.$scratch.'" TEMPLATE template0 ENCODING \'UTF8\'');
    try {
        command(['pg_restore', '-w', '-h', '127.0.0.1', '-p', $port, '-U', 'girgit_local', '--single-transaction',
            '--no-owner', '--no-acl', '--no-tablespaces', '-d', $scratch, $dump], ['PGPASSWORD' => $password]);
        $db->exec('ALTER DATABASE "'.$scratch.'" RENAME TO "'.$name.'"');
    } catch (Throwable $e) {
        $db->exec('DROP DATABASE "'.$scratch.'"');
        throw $e;
    }
}

function unpackSnapshot(string $archive, string $key, string $temp, string $backend, string $workspace, bool $restore): void
{
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::RDONLY) !== true || !$zip->setPassword($key) || ($raw = $zip->getFromName('manifest')) === false) {
        throw new RuntimeException('El respaldo o la clave son incorrectos.');
    }
    $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    if ($manifest['version'] !== 1 || $zip->numFiles !== count($manifest['items']) + 1) {
        throw new RuntimeException('El respaldo está incompleto.');
    }
    $files = $databases = [];
    foreach ($manifest['items'] as $i => $item) {
        $stream = $zip->getStream((string) $i);
        if (!$stream) {
            throw new RuntimeException('Archivo cifrado ilegible.');
        }
        $payload = $temp.'/'.$i;
        $out = fopen($payload, 'xb');
        $ok = stream_copy_to_stream($stream, $out);
        fclose($out);
        fclose($stream);
        if ($ok === false || !hash_equals($item['digest'], hash_file('sha256', $payload))) {
            throw new RuntimeException('Los datos del respaldo cambiaron o están dañados.');
        }
        if ($item['kind'] === 'db') {
            $databases[databaseName($item['name'])] = $payload;
        } else {
            $files[destination($item['name'], $backend, $workspace)] = $payload;
        }
    }
    $zip->close();
    echo 'Integridad comprobada: '.count($databases).' bases y '.count($files)." archivos.\n";
    if (!$restore) {
        return;
    }
    $port = (string) (int) getenv('GIRGIT_PG_PORT');
    $password = trim(file_get_contents($workspace.'/.girgit-local/pg.key'));
    $db = new PDO("pgsql:host=127.0.0.1;port=$port;dbname=postgres", 'girgit_local', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $cluster = realpath($db->query('SHOW data_directory')->fetchColumn());
    if (!$cluster || strcasecmp($cluster, (string) realpath($workspace.'/.girgit-local/pgdata')) !== 0) {
        throw new RuntimeException('El servidor no corresponde al clúster privado de esta copia.');
    }
    $environment = $backend.'/.env';
    $fontIndex = $files[$backend.'/storage/fonts/installed-fonts.json'] ?? null;
    if ($fontIndex !== null) {
        $families = json_decode(file_get_contents($fontIndex), true, flags: JSON_THROW_ON_ERROR);
        foreach ($families as &$variants) {
            foreach ($variants as &$variant) {
                $base = basename(str_replace('\\', '/', $variant));
                if (isset($files[$backend.'/storage/fonts/'.$base.'.ttf']) || isset($files[$backend.'/storage/fonts/'.$base.'.ufm'])) {
                    $variant = $base;
                }
            }
            unset($variant);
        }
        unset($variants);
        file_put_contents($fontIndex, json_encode($families, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }
    $config = file_get_contents($files[$environment]);
    foreach (['DB_HOST'=>'127.0.0.1','DB_PORT'=>$port,'DB_USERNAME'=>'girgit_local','DB_PASSWORD'=>$password] as $field => $value) {
        $config = preg_replace('/^'.$field.'=.*(?:\r?\n|$)/m', '', $config).PHP_EOL.$field.'='.$value.PHP_EOL;
    }
    file_put_contents($files[$environment], $config);
    $envPayload = $files[$environment];
    unset($files[$environment]);
    $files[$environment] = $envPayload; // .env habilita el arranque solo al completar almacenamiento y bases.
    foreach ($files as $target => $payload) {
        if (file_exists($target) && hash_file('sha256', $target) !== hash_file('sha256', $payload)) {
            throw new RuntimeException('Hay un archivo local diferente en el destino. Use clones limpios.');
        }
    }
    foreach ($databases as $name => $payload) {
        restoreDatabase($db, $name, $payload, $port, $password);
    }
    $fs = new Filesystem();
    foreach ($files as $target => $payload) {
        if (!file_exists($target)) {
            $fs->ensureDirectoryExists(dirname($target));
            // La copia temporal se encuentra en el mismo volumen que el destino.
            if (!$fs->move($payload, $target)) {
                throw new RuntimeException('No se pudo instalar un archivo del respaldo.');
            }
        }
    }
}

[$script, $action, $archive, $keyFile] = $argv;
$temp = ($action === 'restore' ? $workspace.'/.girgit-local' : sys_get_temp_dir()).'/girgit-transfer-'.bin2hex(random_bytes(12));
$fs = new Filesystem();
try {
    $fs->ensureDirectoryExists($temp, 0700);
    $key = trim((string) file_get_contents($keyFile));
    if (!preg_match('/^[0-9a-f]{64}$/D', $key)) {
        throw new RuntimeException('Clave de traslado inválida.');
    }
    match ($action) {
        'export' => createSnapshot($archive, $key, $temp, $backend, $workspace),
        'verify', 'restore' => unpackSnapshot($archive, $key, $temp, $backend, $workspace, $action === 'restore'),
        default => throw new RuntimeException('Acción de traslado desconocida.'),
    };
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    $failed = true;
} finally {
    $fs->deleteDirectory($temp);
}
exit(isset($failed) ? 1 : 0);
