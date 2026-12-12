<?php

declare(strict_types=1);

namespace App\Services;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class DashboardCache
{
    private static function scope(?string $tenantId): string
    {
        return $tenantId === null ? 'platform' : 'school:'.$tenantId;
    }

    public static function remember(?string $tenantId, string $viewer, array $audience, Closure $load): array
    {
        $cache = Cache::store('dashboard');
        $scope = self::scope($tenantId);
        $version = $cache->remember('revision:'.$scope, 600, static fn () => (string) Str::uuid());
        // Overwrite one slot per viewer; a new revision must not leave a new database row.
        $key = 'snapshot:'.hash('sha256', serialize([$scope, $viewer]));
        $stamp = hash('sha256', serialize(['v1', $version, $audience]));
        $cached = $cache->get($key);
        if (($cached['stamp'] ?? null) === $stamp) {
            return $cached['data'];
        }

        $data = $load();
        $cache->put($key, ['stamp' => $stamp, 'data' => $data], 90);

        return $data;
    }

    public static function invalidate(?string $tenantId, array $resources): void
    {
        $relevant = $tenantId === null ? ['schools', 'plans', 'demo-requests', 'all', 'access'] : [
            'academic', 'structure', 'curriculum', 'schedule', 'events', 'attendance', 'enrollment-intake',
            'users', 'rbac', 'access', 'plans', 'institution', 'all', 'aula', 'audit', 'evaluation',
        ];
        if (array_intersect($resources, $relevant)) {
            Cache::store('dashboard')->forget('revision:'.self::scope($tenantId));
        }
    }
}
