# Llevar el entorno local a otro Windows

El traslado reúne la base central, una base por cada colegio o sede del registro central, los archivos de los discos privados y públicos, las fuentes de los PDF, el entorno de Laravel con su clave de cifrado y la configuración local de Vite. Cada copia refleja el momento de la exportación. Los cambios posteriores en los dos equipos son independientes.

## Primer arranque

1. En Windows x64, ten instalado Git para Windows y usa una cuenta con acceso a los tres repositorios. Extrae el RAR en una carpeta nueva y coloca la clave **.key** junto a **INICIAR-GIRCAMPUS.bat**. Conserva su nombre. Deja **datos.zip** dentro de **traslado-girgit**.
2. Haz doble clic en **INICIAR-GIRCAMPUS.bat**. El primer inicio usa internet para clonar backend y frontend en `pedro-dev` y documentación en `main`, y para instalar dependencias. El archivo **traslado-girgit/versiones.json** fija el commit de cada clon. También puedes clonar esas ramas manualmente en la misma carpeta antes de abrir el BAT.
3. El lanzador prepara las bases de datos y los archivos de **storage/app** y **storage/fonts**. Abre Docker Desktop antes del arranque si vas a usar ONLYOFFICE. Para iniciar nuevamente el entorno portátil, abre el mismo BAT.
4. Abre el frontend en **http://localhost:5173**. Para el colegio, usa su subdominio habitual. La API usa el puerto 8000 y Reverb usa el 8080. El proceso inicia también la cola general, el programador y el trabajador de eventos.

El paquete trae PHP, Composer, Node con npm y PostgreSQL nativo. El BAT instala las versiones de las dependencias fijadas por los archivos de bloqueo. En un clon limpio crea una instancia de PostgreSQL dentro de **.girgit-local**, en un puerto libre vinculado a 127.0.0.1. Restaura las bases con sus nombres originales y sustituye en el entorno únicamente la conexión local. La clave original de Laravel permite descifrar la información guardada por la aplicación.

La restauración verifica cada archivo con SHA-256 y publica cada base después de una importación transaccional. Una segunda ejecución reutiliza las bases y el almacenamiento. Las migraciones centrales, las migraciones de los colegios y la sincronización de periodos se ejecutan antes de iniciar los servicios. En un equipo que ya tiene su **.env** de desarrollo, el BAT usa su conexión existente.

Para preparar o comprobar el equipo sin abrir los servicios web, ejecuta desde la carpeta del traslado lo siguiente.

~~~bat
INICIAR-GIRCAMPUS.bat --preparar
~~~

Conserva **traslado-girgit/herramientas** para los siguientes arranques de la instancia portátil. PostgreSQL queda activo al cerrar las ventanas web y se inicia de nuevo con el BAT después de reiniciar Windows. Para detener esa instancia, cierra primero los servicios web y los trabajadores. Desde la carpeta que contiene los repositorios, usa:

~~~bat
traslado-girgit\herramientas\pgsql\bin\pg_ctl.exe stop -D ".girgit-local\pgdata" -m fast -w
~~~

El arranque normal inicia también el visor si Docker está disponible. [Configuración del visor](../README.md#vista-previa-privada-de-documentos-del-aula)

## Actualizar el respaldo

Haz la copia durante una pausa de edición y cargas. Para obtener un corte entre bases y archivos, detén también los trabajadores y el programador durante la exportación. PostgreSQL debe seguir en ejecución. Evita procesar simultáneamente en ambos equipos una misma cola copiada que aún tenga correos pendientes.

En el equipo de origen, con el backend instalado y su PostgreSQL accesible, ejecuta:

~~~powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File .\scripts\local\exportar-traslado.ps1
~~~

Para una copia posterior, publica primero los commits que usarás en el portátil. Usa **-Destino** con una ruta nueva terminada en **traslado-girgit**, fuera de los tres repositorios. Empaqueta esa carpeta y el **INICIAR-GIRCAMPUS.bat** generado a su lado. El exportador muestra la ruta de la clave. Conserva la clave separada y comparte ambos elementos por canales privados. La copia incluye información de los colegios y credenciales locales, y cada exportación genera su propia clave.

Si la preparación se interrumpe, corrige el error indicado y vuelve a ejecutar el mismo BAT con el mismo respaldo. El registro del PostgreSQL portátil queda en **.girgit-local/postgres.log**. Para importar otra fotografía en el mismo equipo usa otra pareja de clones en una carpeta distinta.
