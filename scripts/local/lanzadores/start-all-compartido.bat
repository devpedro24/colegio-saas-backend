@echo off
setlocal
title Campus GirGit - Desarrollo compartido
set "BACKEND_DIR=%~dp0colegio-saas-backend"
set "FRONTEND_DIR=%~dp0colegio-saas-frontend"

if not exist "%BACKEND_DIR%\.env.compartido" (
    echo ERROR: Complete .env.compartido a partir de .env.compartido.example.
    goto :error
)
if not exist "%BACKEND_DIR%\vendor\autoload.php" (
    echo ERROR: Instale las dependencias de Composer del backend.
    goto :error
)
if not exist "%FRONTEND_DIR%\node_modules\.bin\vite.cmd" (
    echo ERROR: Instale las dependencias de npm del frontend.
    goto :error
)
where php >nul 2>&1 || (echo ERROR: PHP no esta en PATH. & goto :error)
where npm.cmd >nul 2>&1 || (echo ERROR: npm no esta en PATH. & goto :error)
if /i not "%~1"=="--preparar" (
    powershell.exe -NoProfile -Command "if (Get-NetTCPConnection -State Listen -LocalPort 5173,8000,8080 -ErrorAction SilentlyContinue) { exit 1 }"
    if errorlevel 1 (
        echo ERROR: Cierre los servicios anteriores en los puertos 5173, 8000 y 8080.
        goto :error
    )
)

set "APP_ENV=compartido"
set "APP_CONFIG_CACHE=bootstrap/cache/config.compartido.php"
set "APP_ROUTES_CACHE=bootstrap/cache/routes.compartido.php"
set "VITE_GIRGIT_SHARED_DEVELOPMENT=true"
set "VITE_REVERB_HOST=localhost"
set "VITE_REVERB_PORT=8080"
set "VITE_REVERB_SCHEME=http"

pushd "%BACKEND_DIR%" || goto :error
for /f "tokens=1,* delims==" %%A in ('findstr /B "REVERB_APP_KEY=" .env.compartido') do set "VITE_REVERB_APP_KEY=%%~B"
php artisan desarrollo:preparar-compartido --no-interaction
if errorlevel 1 (popd & goto :error)
if /i "%~1"=="--preparar" (popd & exit /b 0)
docker compose --env-file .env.compartido -f compose.office.local.yml up -d clamav
if errorlevel 1 echo AVISO: ClamAV no inicio. Las cargas quedan bloqueadas hasta que este disponible.
popd

start "GirGit compartido - Backend :8000" /D "%BACKEND_DIR%" cmd /k "php artisan serve --host=127.0.0.1 --port=8000 --tries=1 --no-reload"
start "GirGit compartido - Reverb :8080" /D "%BACKEND_DIR%" cmd /k "php artisan reverb:start --host=127.0.0.1"
start "GirGit compartido - Cola" /D "%BACKEND_DIR%" cmd /k "php artisan queue:work --queue=realtime,default --sleep=5 --tries=3"
start "GirGit compartido - Frontend :5173" /D "%FRONTEND_DIR%" cmd /k "npm run dev -- --host 127.0.0.1 --port 5173 --strictPort"
echo Campus GirGit compartido: http://app.localhost:5173/auth
exit /b 0

:error
if /i not "%~1"=="--preparar" pause
exit /b 1
