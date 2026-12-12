# Desarrollo compartido con Neon

Cada equipo ejecuta Campus GirGit y ONLYOFFICE en localhost. Los dos perfiles usan el mismo PostgreSQL de desarrollo y el mismo almacén privado. Al guardar un colegio, un recurso o un boletín, el otro equipo consulta el mismo registro y los mismos archivos.

## Arranque en cada PC

1. Instala las dependencias del backend con `composer install` y las del frontend con `npm ci`. Ubica los repositorios en carpetas hermanas.
2. Copia `.env.compartido.example` a `.env.compartido` en el backend. Completa la conexión **directa** de PostgreSQL con TLS y las credenciales de lectura y escritura del almacén privado. Los dos equipos usan la misma `APP_KEY` de este entorno para poder abrir los datos cifrados y resolver los mismos enlaces académicos. Comparte esa configuración por un canal privado. El arranque usa la clave pública de Reverb del perfil en cada frontend local.
3. Abre Docker Desktop y haz doble clic en `start-all-compartido.bat` en la raíz de `Proyecto SASS`, junto a las carpetas del backend y del frontend. El lanzador carga `colegio-saas-backend/.env.compartido` directamente. También puedes ejecutar `start-all.bat --compartido` desde esa misma carpeta. Cierra los servicios locales que estén ocupando los puertos 5173, 8000 y 8080 antes de cambiar de perfil. El arranque levanta ClamAV en el puerto local 3310. Las cargas estarán disponibles cuando el escáner termine de iniciar.
4. Para Office, configura `AULA_OFFICE_JWT_SECRET` con el JWT del contenedor de ese equipo. Puedes iniciarlo desde el backend con `docker compose --env-file .env.compartido -f compose.office.local.yml up -d`. El navegador usa `AULA_OFFICE_URL` y Docker descarga el documento autorizado desde `AULA_OFFICE_BACKEND_URL`.
5. Entra en `http://app.localhost:5173/auth` con una cuenta del entorno compartido. El perfil consulta la revisión de datos cada 15 segundos mientras la pestaña está visible y actualiza los datos de la vista cuando cambia.

El entorno compartido parte de una copia de PostgreSQL local y de los archivos de la aplicación. La copia conserva las cuentas y la clave de cifrado del origen, así que puedes usar tus credenciales habituales. A partir del traslado, ejecuta el perfil compartido para que los cambios que hagan ambos equipos se guarden en Neon.

La creación de colegios necesita que el usuario de PostgreSQL pueda crear bases en ese proyecto. El almacén usa un bucket privado de la misma rama de Neon, con acceso desde Laravel. Los PDF generados y los adjuntos conservan su autorización por colegio.

## Cambios de esquema

El arranque adquiere un bloqueo de PostgreSQL para aplicar las migraciones pendientes de la base central y las bases de los colegios. Si el otro equipo arranca a la vez, espera a que termine esa operación y comprueba las suyas. Antes de aplicar una migración que elimine tablas o columnas, pruébala en una base aparte y coordina la versión del código con el otro equipo. Puedes ejecutar solo la preparación con `start-all.bat --compartido --preparar`.

El correo del perfil empieza con el transporte de prueba `array`. La cola general se ejecuta durante la sesión. Para pruebas de tareas programadas, un solo equipo puede ejecutar `php artisan schedule:work` y `php artisan queue:work event_mail --queue=event-mail` en terminales con `APP_ENV=compartido` y `APP_CONFIG_CACHE=bootstrap/cache/config.compartido.php` en el entorno. Usa cuentas de prueba.

Neon mantiene los datos cuando ambos equipos están apagados. Al terminar una sesión de trabajo, cierra las ventanas del arranque compartido y la aplicación. La cola y las consultas periódicas mantienen activo PostgreSQL y consumen la cuota de cómputo del [plan Free](https://neon.com/pricing).
