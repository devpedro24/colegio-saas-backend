# Llevar el entorno local a otro Windows

El traslado reúne la base central, una base por cada colegio o sede del registro central, los archivos de los discos privados y públicos, las fuentes de los PDF, el entorno de Laravel con su clave de cifrado y la configuración local de Vite. Cada copia refleja el momento de la exportación. Los cambios posteriores en los dos equipos son independientes.

## Primer arranque

1. En Windows x64, clona las ramas de desarrollo de los dos proyectos en carpetas hermanas llamadas **colegio-saas-backend** y **colegio-saas-frontend**. La documentación puede clonarse al lado. Usa las versiones de código correspondientes al respaldo o versiones posteriores compatibles.
2. Copia la carpeta privada **traslado-girgit** junto a los repositorios. Lleva por separado el archivo **.key** indicado al exportar y colócalo también junto a los repositorios. Conserva el nombre del archivo. El equipo de origen también puede leer esa clave desde la carpeta de claves de GirGit en el perfil del usuario.
3. Haz doble clic en **start-all-con-instalacion.bat** dentro del backend. También puedes copiar ese BAT junto a los dos repositorios y abrirlo allí. El primer arranque requiere acceso a los registros de paquetes que falten en las cachés de Composer y npm.
4. Abre el frontend en **http://localhost:5173**. Para el colegio, usa su subdominio habitual. La API usa el puerto 8000 y Reverb usa el 8080. El proceso inicia también la cola general, el programador y el trabajador de eventos.

El paquete trae PHP, Composer, Node con npm y PostgreSQL nativo. El BAT instala las versiones de las dependencias fijadas por los archivos de bloqueo. En un clon limpio crea una instancia de PostgreSQL dentro de **.girgit-local**, en un puerto libre vinculado a 127.0.0.1. Restaura las bases con sus nombres originales y sustituye en el entorno únicamente la conexión local. La clave original de Laravel permite descifrar la información guardada por la aplicación.

La restauración verifica cada archivo con SHA-256 y publica cada base después de una importación transaccional. Una segunda ejecución reutiliza las bases y el almacenamiento. Las migraciones centrales, las migraciones de los colegios y la sincronización de periodos se ejecutan antes de iniciar los servicios. En un equipo que ya tiene su **.env** de desarrollo, el BAT usa su conexión existente.

Para preparar o comprobar el equipo sin abrir los servicios, ejecuta desde el backend lo siguiente.

~~~bat
start-all-con-instalacion.bat --preparar
~~~

Conserva **traslado-girgit/herramientas** para los siguientes arranques de la instancia portátil. PostgreSQL queda activo al cerrar las ventanas web y se inicia de nuevo con el BAT después de reiniciar Windows. Para detener esa instancia, cierra primero los servicios web y los trabajadores. Desde la carpeta que contiene los repositorios, usa:

~~~bat
traslado-girgit\herramientas\pgsql\bin\pg_ctl.exe stop -D ".girgit-local\pgdata" -m fast -w
~~~

El visor de Office conserva su procedimiento de Docker independiente. Los archivos adjuntos forman parte del traslado. [Configuración del visor](../README.md#vista-previa-privada-de-documentos-del-aula)

## Actualizar el respaldo

Haz la copia durante una pausa de edición y cargas. Para obtener un corte entre bases y archivos, detén también los trabajadores y el programador durante la exportación. PostgreSQL debe seguir en ejecución. Evita procesar simultáneamente en ambos equipos una misma cola copiada que aún tenga correos pendientes.

En el equipo de origen, con el backend instalado y su PostgreSQL accesible, ejecuta:

~~~powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\scripts\local\exportar-traslado.ps1
~~~

Para una copia posterior, usa **-Destino** con una carpeta nueva fuera de los repositorios. En el equipo nuevo llámala **traslado-girgit**. El exportador muestra dónde quedó la carpeta y la ruta de la clave separada. Conserva ambas por canales privados. La copia incluye información de los colegios y credenciales locales, y cada exportación genera su propia clave.

Si la preparación se interrumpe, corrige el error indicado y vuelve a ejecutar el mismo BAT con el mismo respaldo. El registro del PostgreSQL portátil queda en **.girgit-local/postgres.log**. Para importar otra fotografía en el mismo equipo usa otra pareja de clones en una carpeta distinta.
