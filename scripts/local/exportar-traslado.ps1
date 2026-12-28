param([string]$Destino, [string]$PgBin, [string]$ComposerPhar)
$ErrorActionPreference = 'Stop'
$backend = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$workspace = Split-Path $backend
if (Test-Path -LiteralPath "$workspace\.girgit-local\instancia.json") {
    $kit = if ($env:GIRGIT_KIT) { $env:GIRGIT_KIT } else { "$workspace\traslado-girgit" }
    $env:GIRGIT_PHP_DIR = "$kit\herramientas\php"
    $env:PHPRC = "$env:GIRGIT_PHP_DIR\php.ini"
    $env:PATH = "$env:GIRGIT_PHP_DIR;$kit\herramientas\node;$kit\herramientas\pgsql\bin;$env:PATH"
    if (!$ComposerPhar) { $ComposerPhar = "$env:GIRGIT_PHP_DIR\composer.phar" }
}
if (!$Destino) { $Destino = Join-Path $workspace 'traslado-girgit' }
$Destino = [IO.Path]::GetFullPath($Destino)
if (Test-Path -LiteralPath $Destino) { throw 'El destino ya existe. Use -Destino con una carpeta nueva.' }
for ($parent = [IO.DirectoryInfo]$Destino; $parent; $parent = $parent.Parent) {
    if (Test-Path -LiteralPath (Join-Path $parent.FullName '.git')) { throw 'El traslado privado debe quedar fuera de Git.' }
}
if (!$PgBin) {
    $pgTool = Get-Command pg_dump.exe -ErrorAction SilentlyContinue
    if ($pgTool) { $PgBin = Split-Path $pgTool.Source }
    else {
        $pgHome = Get-ChildItem "$env:ProgramFiles\PostgreSQL" -Directory | Sort-Object { [int]$_.Name } -Descending | Select-Object -First 1
        $PgBin = Join-Path $pgHome.FullName 'bin'
    }
}
$pgHome = Split-Path (Resolve-Path -LiteralPath $PgBin).Path
$phpHome = Split-Path (Get-Command php.exe).Source
$nodeHome = Split-Path (Get-Command node.exe).Source
if (!$ComposerPhar) {
    $composer = Get-Command composer.bat,composer.cmd -ErrorAction SilentlyContinue | Select-Object -First 1
    $ComposerPhar = Join-Path (Split-Path $composer.Source) 'composer.phar'
}
$caFile = (& php -r "echo ini_get('curl.cainfo') ?: ini_get('openssl.cafile');")
if (!(Test-Path -LiteralPath $caFile -PathType Leaf)) { throw 'Configure curl.cainfo en PHP antes de exportar.' }
$env:PATH = "$PgBin;$env:PATH"
$nonce = [guid]::NewGuid().ToString('N')
$staging = "$Destino.incompleto-$nonce"
$runtimes = Join-Path $staging 'herramientas'
$keyDir = Join-Path $env:LOCALAPPDATA 'GirGit\claves-traslado'
$keyFile = Join-Path $keyDir "$nonce.key"
New-Item -ItemType Directory -Path $keyDir -Force | Out-Null
New-Item -ItemType Directory -Path "$runtimes\php","$runtimes\node\node_modules","$runtimes\pgsql" -Force | Out-Null
try {
    $random = New-Object byte[] 32
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($random) } finally { $rng.Dispose() }
    [IO.File]::WriteAllText($keyFile, [BitConverter]::ToString($random).Replace('-','').ToLowerInvariant())
    [IO.File]::WriteAllText("$staging\clave-id.txt", $nonce)
    & php "$PSScriptRoot\snapshot.php" export "$staging\datos.zip" $keyFile
    if ($LASTEXITCODE) { throw 'Fallo la exportacion.' }
    & php "$PSScriptRoot\snapshot.php" verify "$staging\datos.zip" $keyFile
    if ($LASTEXITCODE) { throw 'Fallo la verificacion.' }

    Copy-Item -Path "$phpHome\*.dll" -Destination "$runtimes\php"
    foreach ($item in 'php.exe','ext','license.txt') { Copy-Item -LiteralPath "$phpHome\$item" -Destination "$runtimes\php" -Recurse }
    foreach ($pattern in 'vcruntime140*.dll','msvcp140*.dll','concrt140.dll','vcomp140.dll') {
        Copy-Item -Path "$env:SystemRoot\System32\$pattern" -Destination "$runtimes\php"
    }
    Copy-Item -LiteralPath $caFile -Destination "$runtimes\php\ca.pem"
    Copy-Item -LiteralPath $ComposerPhar -Destination "$runtimes\php\composer.phar"
    $ini = @('[PHP]','extension_dir="${GIRGIT_PHP_DIR}/ext"','curl.cainfo="${GIRGIT_PHP_DIR}/ca.pem"','openssl.cafile="${GIRGIT_PHP_DIR}/ca.pem"','date.timezone=America/Bogota','memory_limit=512M','upload_max_filesize=64M','post_max_size=70M','max_execution_time=120')
    foreach ($extension in 'openssl','curl','fileinfo','gd','intl','mbstring','exif','pdo_pgsql','pgsql','pdo_sqlite','sockets','sodium','zip') { $ini += "extension=$extension" }
    [IO.File]::WriteAllLines("$runtimes\php\php.ini", [string[]]$ini)
    foreach ($item in 'node.exe','npm.cmd','npx.cmd') { Copy-Item -LiteralPath "$nodeHome\$item" -Destination "$runtimes\node" }
    Copy-Item -LiteralPath "$nodeHome\node_modules\npm" -Destination "$runtimes\node\node_modules" -Recurse
    foreach ($item in 'bin','lib','share','server_license.txt','commandlinetools_3rd_party_licenses.txt') {
        Copy-Item -LiteralPath "$pgHome\$item" -Destination "$runtimes\pgsql" -Recurse
    }
    $versions = [ordered]@{}
    foreach ($name in 'colegio-saas-backend','colegio-saas-frontend','documentacion-girgit') {
        $sha = & git -C (Join-Path $workspace $name) rev-parse HEAD
        if ($LASTEXITCODE -or $sha -notmatch '^[0-9a-f]{40}$') { throw "No se pudo identificar la revision de $name." }
        $versions[$name] = $sha
    }
    [IO.File]::WriteAllText("$staging\versiones.json", ($versions | ConvertTo-Json))
    Copy-Item -LiteralPath "$PSScriptRoot\preparar-repositorios.ps1" -Destination $staging
    $launcher = Join-Path (Split-Path $Destino) 'INICIAR-GIRCAMPUS.bat'
    $template = "$PSScriptRoot\lanzadores\INICIAR-GIRCAMPUS.bat"
    if (Test-Path -LiteralPath $launcher) {
        if ([IO.File]::ReadAllText($launcher) -cne [IO.File]::ReadAllText($template)) { throw 'Use una carpeta nueva para el lanzador de esta entrega.' }
    } else { Copy-Item -LiteralPath $template -Destination $launcher }
    [IO.Directory]::Move($staging, $Destino)
    Write-Host "Traslado: $Destino"
    Write-Host "Clave separada: $keyFile"
} finally {
    if ((Test-Path -LiteralPath $staging) -and ((Resolve-Path -LiteralPath $staging).Path -eq "$Destino.incompleto-$nonce")) {
        Remove-Item -LiteralPath $staging -Force -Recurse
        if (Test-Path -LiteralPath $keyFile) { Remove-Item -LiteralPath $keyFile }
    }
}
