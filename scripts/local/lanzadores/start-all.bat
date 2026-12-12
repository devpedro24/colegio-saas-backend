@echo off
setlocal
title Colegio SaaS - Inicio

set "BACKEND_DIR=%~dp0colegio-saas-backend"
set "FRONTEND_DIR=%~dp0colegio-saas-frontend"

if /i "%~1"=="--compartido" (
    call "%~dp0start-all-compartido.bat" "%~2"
    exit /b
)

if not exist "%BACKEND_DIR%\artisan" (
    echo ERROR: No se encontro el backend en "%BACKEND_DIR%".
    goto :error
)
if not exist "%FRONTEND_DIR%\package.json" (
    echo ERROR: No se encontro el frontend en "%FRONTEND_DIR%".
    goto :error
)
if not exist "%BACKEND_DIR%\vendor\autoload.php" (
    echo ERROR: Faltan dependencias PHP. Ejecute composer install en el backend.
    goto :error
)
if not exist "%FRONTEND_DIR%\node_modules\.bin\vite.cmd" (
    echo ERROR: Faltan dependencias JS. Ejecute npm install en el frontend.
    goto :error
)
where php >nul 2>&1 || (echo ERROR: PHP no esta en PATH. & goto :error)
where npm.cmd >nul 2>&1 || (echo ERROR: npm no esta en PATH. & goto :error)

echo Aplicando migraciones pendientes...
pushd "%BACKEND_DIR%" || goto :error
php artisan migrate --force --no-interaction
if errorlevel 1 (popd & goto :error)
php artisan tenants:migrate --force --no-interaction
if errorlevel 1 (popd & goto :error)
php artisan academico:sincronizar-periodos --no-interaction
if errorlevel 1 (popd & goto :error)
popd

start "Colegio SaaS - Backend :8000" /D "%BACKEND_DIR%" cmd /k "php artisan serve --host=127.0.0.1 --port=8000"
start "Colegio SaaS - Reverb :8080" /D "%BACKEND_DIR%" cmd /k "php artisan reverb:start --host=127.0.0.1"
start "Colegio SaaS - Queue" /D "%BACKEND_DIR%" cmd /k "php artisan queue:work --queue=realtime,default --sleep=1 --tries=3"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%BACKEND_DIR%\scripts\event-services.ps1" -Action Start
start "Colegio SaaS - Frontend :5173" /D "%FRONTEND_DIR%" cmd /k "npm run dev -- --host 127.0.0.1 --port 5173 --strictPort"

echo.
echo Frontend: http://localhost:5173
echo Backend:  http://127.0.0.1:8000
echo Colegio:  http://^<slug^>.localhost:5173
echo Cierre las cuatro ventanas de servicio para detener web, realtime y cola general.
echo Scheduler y cola de eventos funcionan ocultos. Para detenerlos:
echo powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%BACKEND_DIR%\scripts\event-services.ps1" -Action Stop
exit /b 0

:error
echo No se pudo iniciar el proyecto. Revise el error anterior.
pause
exit /b 1
