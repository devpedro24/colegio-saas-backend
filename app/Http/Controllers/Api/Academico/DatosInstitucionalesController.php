<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Academico;

use App\Events\TenantDataChanged;
use App\Http\Controllers\Controller;
use App\Models\Academico\DatosInstitucionales;
use App\Models\Tenant;
use App\Services\ConfigurationGate;
use App\Support\Audit\AuditLogger;
use App\Support\InstitutionInput;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Datos institucionales del colegio (bloque 1) — BD del tenant.
 *
 * Singleton: una sola fila por colegio. `show` la devuelve (o vacia si aun no
 * existe) y `update` hace upsert sobre esa unica fila. No se versiona por ano
 * lectivo. Protegido por el permiso `academico.configurar`.
 */
class DatosInstitucionalesController extends Controller
{
    /** Zona del colegio, compartida por los módulos; no depende del plan Aula. */
    public function zonaHoraria(): JsonResponse
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $zones = collect(DateTimeZone::listIdentifiers())->map(function (string $id) use ($now): array {
            $offset = (new DateTimeZone($id))->getOffset($now);
            $sign = $offset < 0 ? '-' : '+';
            $minutes = abs($offset) / 60;

            return ['id' => $id, 'offset' => sprintf('UTC%s%02d:%02d', $sign, intdiv((int) $minutes, 60), (int) $minutes % 60),
                'offset_minutos' => (int) $minutes * ($offset < 0 ? -1 : 1)];
        })->sortBy([['offset_minutos', 'asc'], ['id', 'asc']])->values()
            ->map(fn (array $zone) => ['id' => $zone['id'], 'offset' => $zone['offset']]);

        return response()->json(['data' => ['zona_horaria' => tenant()->colegioPrincipal()->fresh()->zonaHorariaInstitucional(),
            'zonas' => $zones]]);
    }

    public function guardarZonaHoraria(Request $request): JsonResponse
    {
        $data = $request->validate(['zona_horaria' => ['required', 'string', Rule::in(DateTimeZone::listIdentifiers())]]);
        $colegio = tenant()->colegioPrincipal()->fresh();
        $before = $colegio->zonaHorariaInstitucional();
        $colegio->update(['timezone' => $data['zona_horaria']]);
        AuditLogger::tenant($request->user(), 'UPDATE', 'config.zona_horaria', (string) $colegio->id,
            ['zona_horaria' => $before], ['zona_horaria' => $data['zona_horaria']]);

        return response()->json(['data' => ['zona_horaria' => $data['zona_horaria']]]);
    }

    /** Devuelve la ficha institucional (singleton); null si aun no se ha creado. */
    public function show(Request $request): JsonResponse
    {
        $datos = DatosInstitucionales::query()->first();

        return response()->json(['data' => $this->present($datos),
            'directorio_publico' => $this->puedeAutorizarDirectorio($request) ? tenant()->public_directory : null,
        ]);
    }

    private function puedeAutorizarDirectorio(Request $request): bool
    {
        $user = $request->user();

        return tenant()->tipo === Tenant::TIPO_COLEGIO && tenant()->parent_id === null
            && $user->role === 'rector' && $user->hasRole('rector') && ! $user->esSuperadminPlataforma();
    }

    public function guardarDirectorioPublico(Request $request): JsonResponse
    {
        abort_unless($this->puedeAutorizarDirectorio($request), 403);
        $request->validate(['visible' => ['required', 'boolean']]);
        $visible = $request->boolean('visible');
        $changed = Tenant::whereKey(tenant()->getKey())->where('public_directory', ! $visible)
            ->update(['public_directory' => $visible]);
        if ($changed) {
            AuditLogger::tenant($request->user(), 'UPDATE', 'config.directorio_publico', (string) tenant()->getKey(),
                ['visible' => ! $visible], ['visible' => $visible]);
        }

        return response()->json(['directorio_publico' => $visible]);
    }

    /** Crea o actualiza (upsert) la unica fila de datos institucionales. */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([...InstitutionInput::rules(),
            'logo_documentos' => ['nullable', 'string', 'max:2048'],
            'isotipo' => ['nullable', 'string', 'max:2048'],
            'colores' => ['nullable', 'array'],
        ]);
        $data = InstitutionInput::normalize($data);

        $datos = DatosInstitucionales::query()->first();
        $existia = $datos !== null;
        $prev = $existia ? $datos->only(array_keys($data)) : null;

        if (! $existia) {
            $datos = new DatosInstitucionales;
        }

        $datos->fill($data)->save();

        AuditLogger::tenant(
            $request->user(),
            $existia ? 'UPDATE' : 'CREATE',
            'config.datos_institucionales',
            (string) $datos->id,
            $prev,
            $datos->only(array_keys($data)),
        );

        // Gate de operabilidad: si este bloque completa la config minima, activa.
        ConfigurationGate::maybeActivate($request->user());

        try {
            TenantDataChanged::dispatch('datos_institucionales', 'updated', $datos->nombre);
        } catch (\Throwable) {
        }

        return response()->json(['data' => $this->present($datos)]);
    }

    /** La ficha es un singleton: no hay motivo para exponer su clave interna. */
    private function present(?DatosInstitucionales $datos): ?array
    {
        return $datos?->only(['nombre', 'nit', 'resolucion_men', 'direccion', 'telefono', 'correo']);
    }
}
