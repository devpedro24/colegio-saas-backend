<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use App\Events\ApplicationChanged;
use App\Services\DashboardCache;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** One notification per affected school and HTTP request, after committed writes. */
final class RealtimeChanges
{
    private bool $buffering = false;

    private array $pending = [];

    public function begin(): void
    {
        $this->pending = [];
        $this->buffering = true;
    }

    public function record(?string $tenantId, string $resource = 'all', ?Connection $connection = null): void
    {
        // Capture the tenant NOW: child-school operations can restore another context later.
        $enqueue = function () use ($tenantId, $resource): void {
            if ($this->buffering) {
                $key = $tenantId === null ? 'platform' : 'tenant:'.$tenantId;
                $this->pending[$key]['tenant'] = $tenantId;
                $this->pending[$key]['resources'][$resource] = true;
            } else {
                $this->publish($tenantId, [$resource]);
            }
        };
        $connection ??= DB::connection();
        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($enqueue);
        } else {
            $enqueue();
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->buffering = false;
        foreach ($pending as $change) {
            $this->publish($change['tenant'], array_keys($change['resources']));
        }
    }

    private function publish(?string $tenantId, array $resources): void
    {
        if (app()->environment('compartido')
            && array_diff($resources, ['aula-progress', 'aula-attempt'])
            && ! request()->is('api/work-drafts', 'api/work-drafts/*', 'api/platform/work-drafts', 'api/platform/work-drafts/*')) {
            try {
                Cache::store('dashboard')->forever(self::revisionKey($tenantId), (string) Str::uuid());
            } catch (\Throwable $error) {
                report($error);
            }
        }
        try {
            DashboardCache::invalidate($tenantId, $resources);
        } catch (\Throwable $error) {
            report($error);
        }
        try {
            ApplicationChanged::dispatch($tenantId, $resources);
        } catch (\Throwable $error) {
            // The write is committed; an unavailable socket must not report a failed save.
            Log::warning('Realtime notification failed', ['tenant' => $tenantId, 'resources' => $resources, 'error' => $error->getMessage()]);
        }
    }

    public static function developmentRevision(?string $tenantId): \Illuminate\Http\JsonResponse
    {
        abort_unless(app()->environment('compartido'), 404);

        return response()->json(['revision' => Cache::store('dashboard')->get(self::revisionKey($tenantId))],
            200, ['Cache-Control' => 'private, no-store']);
    }

    private static function revisionKey(?string $tenantId): string
    {
        return 'desarrollo:revision:'.($tenantId ?? 'plataforma');
    }

    public static function resourceForPath(string $path): string
    {
        if (preg_match('#^/?(?:api/)?(?:platform/)?support(?:/|$|\?)#', $path)) return 'support';
        if (preg_match('#/(?:login-appearance)(?:/|$|\?)#', $path)) return 'login-appearance';
        if (preg_match('#^/?(?:api/)?platform/solicitudes-demo(?:/|$|\?)#', $path)) {
            return 'demo-requests';
        }
        if (preg_match('#^/?(?:api/)?evaluacion/(planillas|componentes|actividades|recuperaciones|areas|anuales)(?:/|$|\?)#', $path)) {
            return 'grades';
        }
        if (preg_match('#^/?(?:api/)?boletines/(emisiones|observaciones|plantillas|predefinidos)(?:/|$|\?)#', $path, $match)) {
            return ['emisiones' => 'bulletin-issues', 'observaciones' => 'bulletin-observations',
                'plantillas' => 'bulletin-templates', 'predefinidos' => 'bulletin-templates'][$match[1]];
        }
        if (preg_match('#^/?(?:api/)?(?:platform/correo-solicitudes|correo-institucional/solicitudes)(?:/|$|\?)#', $path)) {
            return 'school-mail-requests';
        }
        if (preg_match('#^/?(?:api/)?siee/[^/]+/curriculo(?:/|$|\?)#', $path)) {
            return 'curriculum';
        }
        // Las aperturas y el autosalvado son privados del estudiante. No deben
        // invalidar los catálogos del colegio ni provocar una recarga de /me.
        if (preg_match('#^/?(?:api/)?aula/recursos/[^/]+/abrir(?:/|$|\?)#', $path)) {
            return 'aula-progress';
        }
        if (preg_match('#^/?(?:api/)?aula/(?:(?:recursos|entregas)/[^/]+/adjuntos|adjuntos/[^/]+)(?:/|$|\?)#', $path)) {
            return 'aula-content';
        }
        if (preg_match('#^/?(?:api/)?aula/intentos/[^/]+/(?:respuestas|pagina|incidentes)(?:/|$|\?)#', $path)) {
            return 'aula-attempt';
        }
        if (preg_match('#^/?(?:api/)?aula/(?:secciones/[^/]+/recursos|recursos/[^/]+|entregas/[^/]+/calificar|intentos/[^/]+/(?:finalizar|calificar))(?:$|\?)#', $path)) {
            return 'aula-grade';
        }
        $root = explode('/', trim(preg_replace('#^/?api/#', '', $path), '/'))[0];

        return match ($root) {
            'anos-lectivos', 'periodos' => 'academic',
            'estructura' => 'structure',
            'plan-estudios' => 'curriculum',
            'horarios', 'asignaciones' => 'schedule',
            'asistencias' => 'attendance',
            'evaluacion' => 'evaluation',
            'indicadores' => 'indicators',
            'boletines' => 'bulletins',
            'aula' => 'aula',
            'ingreso', 'matriculas', 'ingreso-publico' => 'enrollment-intake',
            'correo-institucional' => 'school-mail',
            'siee', 'config' => 'academic-config',
            'eventos' => 'events',
            'onboarding', 'branding', 'school-branding' => 'institution',
            'usuarios' => 'users',
            'rbac' => 'rbac',
            'colegios' => 'schools',
            'plans', 'planes' => 'plans',
            'account', 'mfa' => 'account',
            'storage' => 'storage',
            default => 'all',
        };
    }
}
