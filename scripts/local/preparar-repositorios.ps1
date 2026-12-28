$ErrorActionPreference = 'Stop'
# Esta copia del script se distribuye en traslado-girgit junto a datos.zip.
$kit = $PSScriptRoot
$workspace = Split-Path $kit
$backend = Join-Path $workspace 'colegio-saas-backend'
$owner = Join-Path $workspace '.girgit-local\instancia.json'
$versions = Get-Content -Raw -LiteralPath (Join-Path $kit 'versiones.json') | ConvertFrom-Json
$keyId = [IO.File]::ReadAllText((Join-Path $kit 'clave-id.txt')).Trim()
if ($keyId -notmatch '^[0-9a-f]{32}$') { throw 'Identificador de copia invalido.' }
if (Test-Path -LiteralPath $owner) {
    $instance = Get-Content -Raw -LiteralPath $owner | ConvertFrom-Json
    $stream = [IO.File]::OpenRead((Join-Path $kit 'datos.zip'))
    $sha256 = [Security.Cryptography.SHA256]::Create()
    try { $hash = [BitConverter]::ToString($sha256.ComputeHash($stream)).Replace('-','') }
    finally { $sha256.Dispose(); $stream.Dispose() }
    if ($instance.snapshot.Replace('-','') -ne $hash) { throw 'Esta carpeta usa otra copia de datos. Extraiga la entrega en otra carpeta.' }
} elseif (Test-Path -LiteralPath (Join-Path $backend '.env')) {
    throw 'Ya existe una instalacion local aqui. Extraiga la entrega en otra carpeta para restaurarla.'
}
if (!(Test-Path -LiteralPath (Join-Path $backend '.env')) -and
    !(Test-Path -LiteralPath (Join-Path $workspace "$keyId.key")) -and
    !(Test-Path -LiteralPath "$env:LOCALAPPDATA\GirGit\claves-traslado\$keyId.key")) {
    throw "Coloque $keyId.key junto a INICIAR-GIRCAMPUS.bat."
}
if (!(Get-Command git.exe -ErrorAction SilentlyContinue)) { throw 'Instale Git para Windows y vuelva a abrir el BAT.' }
$repos = @(
    @{ name='colegio-saas-backend'; owner='devpedro24'; branch='pedro-dev' }
    @{ name='colegio-saas-frontend'; owner='devpedro24'; branch='pedro-dev' }
    @{ name='documentacion-girgit'; owner='sebasdev404'; branch='main' }
)
foreach ($repo in $repos) {
    $name = $repo.name
    $sha = [string]$versions.$name
    if ($sha -notmatch '^[0-9a-f]{40}$') { throw "Falta la revision de $name en versiones.json." }
    $target = Join-Path $workspace $name
    if (!(Test-Path -LiteralPath $target)) {
        $temp = "$target.clon-$([guid]::NewGuid().ToString('N'))"
        $url = "https://github.com/$($repo.owner)/$name.git"
        & git clone --no-checkout --branch $repo.branch $url $temp
        if ($LASTEXITCODE) { throw "No se pudo clonar $name. Compruebe el acceso a GitHub." }
        & git -C $temp checkout -B $repo.branch $sha
        if ($LASTEXITCODE) { throw "No se pudo recuperar la revision de $name." }
        [IO.Directory]::Move($temp, $target)
    } else {
        if (!(Test-Path -LiteralPath "$target\.git")) { throw "La carpeta $name no es un clon. Use una carpeta nueva para la entrega." }
        & git -C $target merge-base --is-ancestor $sha HEAD
        if ($LASTEXITCODE) { throw "El clon $name no incluye la revision del respaldo. Actualice su rama $($repo.branch) o use otra carpeta." }
    }
}
foreach ($launcher in 'start-all-con-instalacion.bat','start-all.bat','start-all-compartido.bat') {
    $target = Join-Path $workspace $launcher
    if (!(Test-Path -LiteralPath $target)) {
        Copy-Item -LiteralPath "$backend\scripts\local\lanzadores\$launcher" -Destination $target
    }
}
