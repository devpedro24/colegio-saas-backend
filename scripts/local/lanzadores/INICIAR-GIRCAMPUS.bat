@echo off
setlocal
set "GIRGIT_KIT=%~dp0traslado-girgit"
if not exist "%GIRGIT_KIT%\preparar-repositorios.ps1" (
    echo Extraiga el paquete completo en una carpeta antes de iniciar.
    goto :error
)
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%GIRGIT_KIT%\preparar-repositorios.ps1"
if errorlevel 1 goto :error
call "%~dp0start-all-con-instalacion.bat" %1
if errorlevel 1 goto :error
if /i "%~1"=="--preparar" exit /b 0
pushd "%~dp0colegio-saas-backend" || goto :error
docker info >nul 2>&1
if errorlevel 1 (
    echo Para usar el visor de Office, abra Docker Desktop y ejecute desde el backend:
    echo docker compose --env-file .env -f compose.office.local.yml up -d office
) else (
    docker compose --env-file .env -f compose.office.local.yml up -d office
    if errorlevel 1 echo Revise el mensaje de Docker para iniciar el visor de Office.
)
popd
exit /b 0
:error
if /i not "%~1"=="--preparar" pause
exit /b 1
