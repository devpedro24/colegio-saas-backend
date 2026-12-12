<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Middleware\InitializeTenancyBySubdomain;
use Illuminate\Support\Facades\Config;
use ReflectionMethod;
use Stancl\Tenancy\Exceptions\NotASubdomainException;
use Tests\TestCase;

/**
 * Identificacion por subdominio con sedes (tenants hijos).
 *
 * El middleware propio calcula el dominio como "host completo menos el
 * dominio central", lo que permite subdominios ANIDADOS:
 * `sede.colegio-x.localhost` → `sede.colegio-x`.
 */
class SubdomainIdentificationTest extends TestCase
{
    /** @return string|NotASubdomainException */
    private function makeSubdomain(string $hostname)
    {
        $middleware = app(InitializeTenancyBySubdomain::class);

        $method = new ReflectionMethod(InitializeTenancyBySubdomain::class, 'makeSubdomain');

        return $method->invoke($middleware, $hostname);
    }

    public function test_colegio_en_dev_identifica_el_slug(): void
    {
        $this->assertSame('colegio-x', $this->makeSubdomain('colegio-x.'.config('frontend.base_domain')));
    }

    public function test_sede_identifica_el_dominio_anidado(): void
    {
        $this->assertSame('sede.colegio-x', $this->makeSubdomain('sede.colegio-x.'.config('frontend.base_domain')));
    }

    public function test_sede_de_varios_niveles_identifica_el_dominio_completo(): void
    {
        $this->assertSame('secundaria.norte.colegio-x', $this->makeSubdomain('secundaria.norte.colegio-x.'.config('frontend.base_domain')));
    }

    public function test_hosts_centrales_no_son_subdominio(): void
    {
        $this->assertInstanceOf(NotASubdomainException::class, $this->makeSubdomain(config('frontend.base_domain')));
        $this->assertInstanceOf(NotASubdomainException::class, $this->makeSubdomain('127.0.0.1'));
    }

    public function test_tercer_dominio_no_es_subdominio(): void
    {
        $this->assertInstanceOf(NotASubdomainException::class, $this->makeSubdomain('sede.misitio.com'));
        $this->assertInstanceOf(NotASubdomainException::class, $this->makeSubdomain('colegio-x.com'));
    }

    public function test_produccion_con_dominio_central_compuesto(): void
    {
        Config::set('tenancy.central_domains', ['midominio.com.co', 'app.midominio.com.co']);
        Config::set('tenancy.base_domains', ['midominio.com.co']);

        $this->assertSame('colegio-x', $this->makeSubdomain('colegio-x.midominio.com.co'));
        $this->assertSame('sede.colegio-x', $this->makeSubdomain('sede.colegio-x.midominio.com.co'));

        $this->assertInstanceOf(NotASubdomainException::class, $this->makeSubdomain('app.midominio.com.co'));
        $this->assertInstanceOf(NotASubdomainException::class, $this->makeSubdomain('otromidominio.com.co'));
    }
}
