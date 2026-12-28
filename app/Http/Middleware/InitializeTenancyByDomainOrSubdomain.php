<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain as DomainMiddleware;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomainOrSubdomain as BaseMiddleware;

/**
 * Resolucion de tenancy por dominio o subdominio, con soporte de sedes
 * (tenants hijos): `sede.colegio-x.localhost` resuelve `sede.colegio-x`.
 *
 * Solo se reemplaza el middleware de subdominios; el de dominio completo
 * (hosts de terceros / centrales) queda igual.
 */
class InitializeTenancyByDomainOrSubdomain extends BaseMiddleware
{
    /**
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $host = $request->getHost();
        foreach (config('tenancy.base_domains') as $base) {
            if ($host === $base || str_ends_with($host, '.'.$base)) {
                return app(InitializeTenancyBySubdomain::class)->handle($request, $next);
            }
        }

        return app(DomainMiddleware::class)->handle($request, $next);
    }
}
