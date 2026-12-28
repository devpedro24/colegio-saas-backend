@echo off
setlocal
title Colegio SaaS - Preparar e iniciar

set "BACKEND_DIR=%~dp0colegio-saas-backend"
if exist "%~dp0artisan" for %%D in ("%~dp0.") do set "BACKEND_DIR=%%~fD"
for %%D in ("%BACKEND_DIR%\..") do set "GIRGIT_ROOT=%%~fD"
set "FRONTEND_DIR=%GIRGIT_ROOT%\colegio-saas-frontend"
if not defined GIRGIT_KIT set "GIRGIT_KIT=%GIRGIT_ROOT%\traslado-girgit"
if not defined GIRGIT_BACKEND_PORT set "GIRGIT_BACKEND_PORT=8000"
if not exist "%BACKEND_DIR%\artisan" goto :error
if not exist "%FRONTEND_DIR%\package-lock.json" goto :error
if not exist "%BACKEND_DIR%\.env" goto :portable
if exist "%GIRGIT_ROOT%\.girgit-local\instancia.json" goto :portable
goto :preparar

:portable
if not exist "%GIRGIT_KIT%\herramientas\php\php.exe" (
    echo Coloque la carpeta privada traslado-girgit junto a los repositorios.
    goto :error
)
set "GIRGIT_PHP_DIR=%GIRGIT_KIT%\herramientas\php"
set "PHPRC=%GIRGIT_PHP_DIR%\php.ini"
set "PATH=%GIRGIT_PHP_DIR%;%GIRGIT_KIT%\herramientas\node;%GIRGIT_KIT%\herramientas\pgsql\bin;%PATH%"

:preparar
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%BACKEND_DIR%\scripts\local\preparar.ps1"
if errorlevel 1 goto :error

echo Aplicando migraciones pendientes...
pushd "%BACKEND_DIR%" || goto :error
php artisan migrate --force --no-interaction
if errorlevel 1 (popd & goto :error)
php artisan tenants:migrate --force --no-interaction
if errorlevel 1 (popd & goto :error)
php artisan academico:sincronizar-periodos --no-interaction
if errorlevel 1 (popd & goto :error)
popd

if /i "%~1"=="--preparar" exit /b 0

rem Preserve PHPRC and GIRGIT_PHP_DIR in the server process; Windows uses one worker.
set "PHP_CLI_SERVER_WORKERS=1"
start "Colegio SaaS - Backend :%GIRGIT_BACKEND_PORT%" /D "%BACKEND_DIR%" cmd /k "php artisan serve --host=127.0.0.1 --port=%GIRGIT_BACKEND_PORT% --no-reload"
start "Colegio SaaS - Reverb :8080" /D "%BACKEND_DIR%" cmd /k "php artisan reverb:start --host=127.0.0.1"
start "Colegio SaaS - Queue" /D "%BACKEND_DIR%" cmd /k "php artisan queue:work --queue=realtime,default --sleep=1 --tries=3"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%BACKEND_DIR%\scripts\event-services.ps1" -Action Start
start "Colegio SaaS - Frontend :5173" /D "%FRONTEND_DIR%" cmd /k "npm run dev -- --host 127.0.0.1 --port 5173 --strictPort"

echo.
echo Frontend: http://localhost:5173
echo Backend:  http://127.0.0.1:%GIRGIT_BACKEND_PORT%
echo Colegio:  http://^<slug^>.localhost:5173
echo Cierre las cuatro ventanas de servicio para detener web, realtime y cola general.
echo Scheduler y cola de eventos funcionan ocultos. Para detenerlos:
echo powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%BACKEND_DIR%\scripts\event-services.ps1" -Action Stop
exit /b 0

:error
echo No se pudo iniciar el proyecto. Revise el error anterior.
if /i not "%~1"=="--preparar" pause
exit /b 1
