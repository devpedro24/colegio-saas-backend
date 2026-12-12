<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Academico\Sede;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PasswordPolicy;
use Database\Seeders\RbacSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Provisiona un colegio (tenant) completo (CU-001):
 * crea el registro + BD aislada, siembra el RBAC y crea el usuario rector.
 *
 * Lo usan tanto el comando `tenant:create` como la API del superadministrador,
 * para que la logica de alta viva en un solo lugar.
 */
class TenantProvisioner
{
    public static function unavailableSlugs(array $slugs): array
    {
        $tenants = Tenant::query()->whereIn('slug', $slugs)->pluck('slug')->all();
        $domains = (new Tenant)->getConnection()->table('domains')->whereIn('domain', $slugs)->pluck('domain')->all();

        return array_values(array_intersect($slugs, ['app', ...$tenants, ...$domains]));
    }

    /**
     * @param  array{name:string, slug:string, rector_email:string, rector_name?:?string, plan?:?string, legal_name?:?string, nit?:?string}  $data
     * @return array{tenant: Tenant, password: string}
     */
    public function provision(array $data): array
    {
        if (app()->environment('compartido')) {
            // A blank PostgreSQL server must receive every tenant migration over the network.
            set_time_limit(900);
        }
        $slug = Str::slug($data['slug']);

        if ($slug === 'app') {
            throw new RuntimeException('El subdominio app está reservado para la plataforma.');
        }

        if (self::unavailableSlugs([$slug])) {
            throw new RuntimeException("Ya existe un colegio con el slug '{$slug}'.");
        }

        $planKey = $data['plan'] ?? Tenant::PLAN_ESTANDAR;
        $commercial = $data['commercial'] ?? null;
        if ($commercial === null && in_array($planKey, ['estandar', 'premium'], true)) {
            $commercial = SchoolSubscription::prepare(\App\Models\Plan::where('key', $planKey)->where('is_active', true)->firstOrFail(), null);
        }
        $tempPassword = PasswordPolicy::temporary();

        /** @var Tenant $tenant */
        $tenant = Tenant::create([
            'name' => $data['name'],
            'slug' => $slug,
            'legal_name' => $data['legal_name'] ?? null,
            'departamento' => $data['departamento'] ?? null,
            'municipio' => $data['municipio'] ?? null,
            'referencia_publica' => $data['referencia_publica'] ?? null,
            'nit' => $data['nit'] ?? null,
            'plan' => $data['plan'] ?? Tenant::PLAN_ESTANDAR,
            'status' => Tenant::STATUS_PROVISIONING,
            'commercial' => $commercial,
            // Se guarda CIFRADA (cast 'encrypted') para poder mostrarla al
            // superadmin mientras siga vigente (must_change_password = true).
            'rector_temporary_password' => $tempPassword,
        ]);

        // Dentro de la BD del colegio: RBAC (sembrado desde central + plan) + rector.
        $originalTenant = tenant();
        try {
            $tenant->run(function () use ($data, $tempPassword) {
                (new RbacSeeder(firstSeed: true))->run();

                $rector = User::create([
                    'name' => $data['rector_name'] ?? 'Rector',
                    'email' => $data['rector_email'],
                    'password' => Hash::make($tempPassword),
                    'role' => 'rector',
                    'status' => 'active',
                    'must_change_password' => true,
                ]);

                $rector->assignRole('rector');
            });
        } finally {
            if ($originalTenant) {
                tenancy()->initialize($originalTenant);
            } else {
                tenancy()->end();
            }
        }

        $tenant->domains()->create(['domain' => $slug]);
        $tenant->update(['status' => Tenant::STATUS_CONFIGURING]);

        return ['tenant' => $tenant, 'password' => $tempPassword];
    }
}
