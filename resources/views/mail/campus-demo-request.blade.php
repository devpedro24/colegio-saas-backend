<!doctype html>
<html lang="es"><body style="font-family:Arial,sans-serif;color:#202e27">
<h1 style="font-size:22px">Solicitud de demo de GirCampus</h1>
<p>Una persona dejó sus datos en la página de GirCampus para conocer la plataforma.</p>
<dl>
    <dt>Nombre completo</dt><dd>{{ $solicitud['nombre'] }}</dd>
    <dt>Correo de contacto</dt><dd>{{ $solicitud['correo'] }}</dd>
    <dt>Celular</dt><dd>{{ $solicitud['celular'] }}</dd>
    <dt>Colegio</dt><dd>{{ $solicitud['colegio'] }}</dd>
    <dt>Cargo</dt><dd>{{ $solicitud['cargo'] }}</dd>
    <dt>Cantidad aproximada de estudiantes</dt><dd>{{ $solicitud['estudiantes'] }}</dd>
</dl>
</body></html>
