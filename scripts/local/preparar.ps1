$ErrorActionPreference = 'Stop'
$backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$workspace = Split-Path $backend
$frontend = Join-Path $workspace 'colegio-saas-frontend'
$local = Join-Path $workspace '.girgit-local'
$kit = $env:GIRGIT_KIT
$owner = Join-Path $local 'instancia.json'
$envFile = Join-Path $backend '.env'
if (!(Test-Path "$frontend\package-lock.json")) { throw 'Se requieren ambos repositorios en carpetas hermanas.' }
New-Item -ItemType Directory -Path $local -Force | Out-Null
# Un segundo arranque nunca instala paquetes ni importa datos mientras el primero trabaja.
$lock = [IO.File]::Open("$local\preparacion.lock",'OpenOrCreate','ReadWrite','None')

function Get-Digest([string]$path) {
    $stream = [IO.File]::OpenRead($path)
    $hash = [Security.Cryptography.SHA256]::Create()
    try { return [BitConverter]::ToString($hash.ComputeHash($stream)) }
    finally { $stream.Dispose(); $hash.Dispose() }
}

function Install-Locked([string]$folder, [string]$lockfile, [string]$entry, [string]$stamp) {
    $digest = Get-Digest "$folder\$lockfile"
    $previous = if (Test-Path $stamp) { [IO.File]::ReadAllText($stamp) }
    if (!(Test-Path -LiteralPath "$folder\$entry") -or ($previous -ne $digest -and ($previous -or $fresh -or $managed))) {
        Push-Location -LiteralPath $folder
        try {
            if ($lockfile -eq 'composer.lock') {
                if ($env:GIRGIT_PHP_DIR) { & php "$env:GIRGIT_PHP_DIR\composer.phar" install --prefer-dist --no-interaction }
                else { & composer install --prefer-dist --no-interaction }
            } else { & npm.cmd ci --no-audit --no-fund --prefer-offline }
            if ($LASTEXITCODE -ne 0) { throw "Fallo la instalacion de $lockfile." }
        } finally { Pop-Location }
    }
    [IO.File]::WriteAllText($stamp, $digest)
}

function Start-PrivatePostgres($instance) {
    $env:GIRGIT_PG_PORT = [string]$instance.port
    $data = Join-Path $local 'pgdata'
    if (!(Test-Path "$data\PG_VERSION")) {
        $pending = Join-Path $local ('init-' + [guid]::NewGuid().ToString('N'))
        & initdb.exe -D $pending -U girgit_local "--pwfile=$local\pg.key" --encoding=UTF8 --auth=scram-sha-256 --no-instructions
        if ($LASTEXITCODE -ne 0) { throw 'Fallo initdb en la instancia privada.' }
        [IO.Directory]::Move($pending, $data)
    }
    & pg_ctl.exe status -D $data *> $null
    if ($LASTEXITCODE -ne 0) {
        & pg_ctl.exe start -D $data -l "$local\postgres.log" -o "-h 127.0.0.1 -p $($instance.port)" -w -t 60
        if ($LASTEXITCODE -ne 0) { throw "PostgreSQL no arranco. Revise $local\postgres.log." }
    }
}

try {
    $managed = Test-Path -LiteralPath $owner
    $fresh = !(Test-Path -LiteralPath $envFile)
    if ($fresh -or $managed) {
        if (!(Test-Path "$kit\herramientas\pgsql\bin\pg_ctl.exe")) { throw 'Coloque traslado-girgit junto a los repositorios.' }
        if ($fresh) {
            $keyId = [IO.File]::ReadAllText("$kit\clave-id.txt").Trim()
            if ($keyId -notmatch '^[a-f0-9]{32}$') { throw 'Identificador de respaldo invalido.' }
            $keyFile = Join-Path "$env:LOCALAPPDATA\GirGit\claves-traslado" "$keyId.key"
            if (!(Test-Path -LiteralPath $keyFile)) { $keyFile = Join-Path $workspace "$keyId.key" }
            if (!(Test-Path -LiteralPath $keyFile)) { throw "Copie la clave $keyId.key junto a los repositorios." }
            $archive = Join-Path $kit 'datos.zip'
            $snapshotHash = Get-Digest $archive
        }
    }
    Install-Locked $backend 'composer.lock' 'vendor\autoload.php' "$local\composer.hash"
    Install-Locked $frontend 'package-lock.json' 'node_modules\.bin\vite.cmd' "$local\npm.hash"
    if (!$fresh -and !$managed) { return }
    if (!$managed) {
        if (Test-Path "$local\pgdata") { throw 'Ya existe una instancia sin identificar. Use otra carpeta para los clones.' }
        $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
        $listener.Start()
        try { $port = $listener.LocalEndpoint.Port } finally { $listener.Stop() }
        $random = New-Object byte[] 32
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($random) } finally { $rng.Dispose() }
        [IO.File]::WriteAllText("$local\pg.key", [BitConverter]::ToString($random).Replace('-',''))
        $instance = @{ port = $port; snapshot = $snapshotHash }
        [IO.File]::WriteAllText("$owner.tmp", ($instance | ConvertTo-Json))
        [IO.File]::Move("$owner.tmp", $owner)
    } else { $instance = [IO.File]::ReadAllText($owner) | ConvertFrom-Json }
    if ($fresh -and $snapshotHash -ne $instance.snapshot) { throw 'Esta instancia pertenece a otra copia de datos.' }
    Start-PrivatePostgres $instance
    if ($fresh) {
        & php "$PSScriptRoot\snapshot.php" restore $archive $keyFile
        if ($LASTEXITCODE -ne 0) { throw 'Fallo la restauracion. El arranque se ha detenido.' }
    }
} finally { $lock.Dispose() }
