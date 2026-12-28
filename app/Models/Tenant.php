<?php

declare(strict_types=1);

namespace App\Models;

use Stancl\Tenancy\Contracts\TenantWithDatabase;
use Stancl\Tenancy\Database\Concerns\HasDatabase;
use Stancl\Tenancy\Database\Concerns\HasDomains;
use Stancl\Tenancy\Database\Models\Tenant as BaseTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Tenant = Colegio.
 *
 * Cada colegio es un tenant aislado con su propia base de datos PostgreSQL
 * (RN-AI-001) y su propio subdominio `<slug>.<dominio>` (RN-AU-001).
 *
 * - `id`   : UUID inmutable, clave interna para logs/backups/integraciones.
 * - `slug` : identificador legible que forma el subdominio; mutable solo por
 *            el superadministrador y con cuarentena al reutilizarse (RN-MT-240).
 *
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $plan
 * @property string $status
 * @property string $calendar
 * @property string $locale
 * @property string $timezone
 */
class Tenant extends BaseTenant implements TenantWithDatabase
{
    use HasDatabase;
    use HasDomains;

    /** Restore the previous database context even when a tenant callback fails. */
    public function run(callable $callback)
    {
        $previous = tenant();
        tenancy()->initialize($this);

        try {
            return $callback($this);
        } finally {
            if ($previous) {
                tenancy()->initialize($previous);
            } else {
                tenancy()->end();
            }
        }
    }

    /**
     * Maquina de estados del tenant (RN-T-001..004).
     * El tenant nace en PROVISIONING, pasa a CONFIGURING mientras el rector
     * completa la configuracion minima obligatoria, y a ACTIVE cuando opera.
     */
    public const STATUS_PROVISIONING = 'provisioning';
    public const STATUS_CONFIGURING = 'configuring';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_CANCELLATION_REQUESTED = 'cancellation_requested';
    public const STATUS_FINALIZED = 'finalized';
    public const STATUS_IN_RETENTION = 'in_retention';
    public const STATUS_DELETED = 'deleted';

    public const MEMBERSHIP_ACTIVE = 'active';
    public const MEMBERSHIP_SUSPENDED = 'suspended';
    public const MEMBERSHIP_PENDING = 'pending';

    public function membershipStatus(): string
    {
        // Los colegios sin una decisión comercial explícita conservan el estado derivado de su alta.
        return $this->membership_status ?? match ($this->status) {
            self::STATUS_ACTIVE => self::MEMBERSHIP_ACTIVE,
            self::STATUS_PROVISIONING, self::STATUS_CONFIGURING => self::MEMBERSHIP_PENDING,
            default => self::MEMBERSHIP_SUSPENDED,
        };
    }

    /** Catálogo comercial; la cantidad de estudiantes se contrata por colegio. */
    public const PLAN_ESENCIAL = 'esencial';   // Solo referencias históricas; no se comercializa.
    public const PLAN_ESTANDAR = 'estandar';   // Capacidad definida por contrato.
    public const PLAN_PREMIUM = 'premium';     // Capacidad definida por contrato.

    /** Tipo de tenant: colegio principal o sede (tenant hijo). */
    public const TIPO_COLEGIO = 'colegio';
    public const TIPO_SEDE = 'sede';

    /**
     * Columnas reales de la tabla `tenants` (el resto vive en la columna JSON `data`).
     */
    public static function getCustomColumns(): array
    {
        return [
            'id',
            'name',
            'slug',
            'public_directory',
            'departamento',
            'municipio',
            'referencia_publica',
            'legal_name',
            'nit',
            'plan',
            'status',
            'membership_status',
            'billing_date',
            'tipo',
            'parent_id',
            'rector_temporary_password',
            'calendar',
            'locale',
            'timezone',
        ];
    }

    /** Tenant padre (el colegio) cuando este tenant es una sede. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'parent_id', 'id');
    }

    /** La zona horaria es una preferencia del colegio, compartida por sus sedes. */
    public function colegioPrincipal(): self
    {
        return $this->tipo === self::TIPO_SEDE && $this->parent_id
            ? ($this->parent ?? $this)
            : $this;
    }

    public function zonaHorariaInstitucional(): string
    {
        return $this->colegioPrincipal()->timezone ?: 'America/Bogota';
    }

    /** Sedes de este colegio (tenants hijos). */
    public function sedes(): HasMany
    {
        return $this->hasMany(Tenant::class, 'parent_id', 'id');
    }

    /**
     * La contrasena temporal del rector se guarda cifrada en reposo
     * (RN-SE-*): solo se descifra para el superadmin cuando sigue vigente.
     */
    protected $casts = [
        'public_directory' => 'boolean',
        'rector_temporary_password' => 'encrypted',
        'billing_date' => 'immutable_date',
    ];
}
