<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Platform;

use App\Events\PlatformDataChanged;
use App\Events\TenantChanged;
use App\Http\Controllers\Controller;
use App\Http\Controllers\PaginatesRequests;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SchoolRoleSynchronizer;
use App\Services\SchoolSubscription;
use App\Services\TenantOnboarding;
use App\Services\TenantProvisioner;
use App\Support\Audit\AuditLogger;
use App\Support\PasswordPolicy;
use App\Support\SchoolLocation;
use App\Support\Storage\DiskFile;
use App\Services\Ingreso\EnrollmentSubmission;
use Illuminate\Database\UniqueConstraintViolationException;
use App\Tenancy\TenantDatabaseName;
use Database\Seeders\RbacSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gestion de colegios (tenants) desde el panel del superadministrador.
 * Rutas centrales (dominio de plataforma), protegidas por auth + platform.
 */
class ColegioController extends Controller
{
    use PaginatesRequests;

    private const SLUG_PATTERN = 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D';

    public function geography(): JsonResponse
    {
        return response()->json(['data' => EnrollmentSubmission::geography()]);
    }

    public function availability(Request $request): JsonResponse
    {
        $data = $request->validate(['opciones' => ['required', 'array', 'list', 'min:1', 'max:5'],
            'opciones.*' => ['required', 'string', 'max:63', self::SLUG_PATTERN, 'distinct']]);

        return response()->json(['ocupados' => TenantProvisioner::unavailableSlugs($data['opciones'])])
            ->header('Cache-Control', 'private, no-store');
    }

    /** Lista todos los colegios (las sedes/tenants hijo quedan fuera). */
    public function index(Request $request): JsonResponse
    {
        $result = Tenant::query()
            ->where('tipo', '!=', Tenant::TIPO_SEDE)
            ->when($request->boolean('active_only'), fn ($query) => $query->where(fn ($query) => $query
                ->where('membership_status', Tenant::MEMBERSHIP_ACTIVE)
                ->orWhere(fn ($legacy) => $legacy->whereNull('membership_status')->where('status', Tenant::STATUS_ACTIVE))))
            ->orderByDesc('created_at')
            ->orderBy('slug')
            ->paginate($this->resolvePerPage($request))
            ->through(fn (Tenant $tenant) => $this->present($tenant));

        return $this->paginatedResponse($result);
    }

    /** Crea (provisiona) un colegio nuevo. */
    public function store(Request $request, TenantProvisioner $provisioner): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['bail', 'required', 'string', 'max:63', self::SLUG_PATTERN, 'not_in:app', Rule::unique('tenants', 'slug')],
            ...SchoolLocation::rules($request->input('departamento')),
            'rector_email' => ['required', 'email'],
            'rector_name' => ['nullable', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'nit' => ['nullable', 'string', 'max:60'],
            // El plan debe existir en la tabla de planes (los administra el superadmin).
            'plan' => ['nullable', 'string', 'exists:plans,key'],
        ]);

        $data['plan'] ??= 'estandar';
        abort_unless(in_array($data['plan'], ['estandar', 'premium'], true), 422);
        $data['commercial'] = SchoolSubscription::prepare(Plan::where('key', $data['plan'])->where('is_active', true)->firstOrFail(), SchoolSubscription::validate($request));

        try {
            ['tenant' => $tenant, 'password' => $password] = $provisioner->provision($data);
        } catch (UniqueConstraintViolationException $exception) {
            if (! str_contains($exception->getSql(), 'insert into "tenants"') || ! Tenant::where('slug', $data['slug'])->exists()) {
                throw $exception;
            }
            return response()->json(['message' => 'Subdominio ocupado.', 'errors' => ['slug' => ['Elige otro subdominio.']]], 422);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        PlatformDataChanged::dispatch('colegios', 'created');

        AuditLogger::platform(
            $request->user(),
            'CREATE',
            'colegio',
            (string) $tenant->id,
            null,
            [
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                ...$tenant->only(['departamento', 'municipio', 'referencia_publica']),
                'plan' => $tenant->plan,
                'subscription' => $tenant->commercial,
                'status' => $tenant->status,
            ],
            null,
            (string) $tenant->id,
        );

        return response()->json([
            'colegio' => $this->present($tenant),
            // La contrasena temporal del rector se muestra UNA sola vez.
            'rector_password' => $password,
        ], 201);
    }

    /** Detalle de un colegio. */
    public function show(string $slug): JsonResponse
    {
        $tenant = $this->findColegio($slug);

        return response()->json(['colegio' => $this->present($tenant)]);
    }

    public function logo(string $slug): Response
    {
        $tenant = $this->findColegio($slug);
        if (in_array($tenant->status, [Tenant::STATUS_PROVISIONING, Tenant::STATUS_DELETED], true)) {
            return response()->noContent();
        }

        return $tenant->run(function (): Response {
            $path = TenantOnboarding::logoReadPath();
            if (! Storage::disk('tenant')->exists($path)) {
                return response()->noContent();
            }

            return DiskFile::respond('tenant', $path, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }

    /** Edita los datos del colegio (nombre, razon social, NIT, plan). */
    public function update(Request $request, string $slug): JsonResponse
    {
        $tenant = $this->findColegio($slug);
        $before = ['name' => $tenant->name, 'slug' => $tenant->slug, 'legal_name' => $tenant->legal_name,
            'nit' => $tenant->nit, 'plan' => $tenant->plan, 'subscription' => $tenant->commercial,
            ...$tenant->only(['departamento', 'municipio', 'referencia_publica'])];

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:120', 'not_in:app', 'regex:/^[a-z0-9-]+$/'],
            ...SchoolLocation::rules($request->input('departamento', $tenant->departamento)),
            'legal_name' => ['nullable', 'string', 'max:255'],
            'nit' => ['nullable', 'string', 'max:60'],
            'plan' => ['required', 'string', 'exists:plans,key'],
        ]);

        abort_unless(in_array($data['plan'], ['estandar', 'premium'], true), 422);
        $commercial = SchoolSubscription::prepare(Plan::where('key', $data['plan'])->where('is_active', true)->firstOrFail(), SchoolSubscription::validate($request), $tenant);

        $slugChanged = ! empty($data['slug']) && $data['slug'] !== $tenant->slug;
        $nameChanged = $data['name'] !== $tenant->name;

        // Guardamos el nombre de BD ACTUAL antes de cualquier cambio.
        $oldDbName = $tenant->getInternal('db_name') ?? TenantDatabaseName::for($tenant);

        if ($slugChanged) {
            if (Tenant::where('slug', $data['slug'])->where('id', '!=', $tenant->id)->exists()) {
                return response()->json(['message' => 'Ya existe un colegio con ese identificador.'], 422);
            }

            $tenant->update(['slug' => $data['slug']]);
            $tenant->domains()->update(['domain' => $data['slug']]);

            foreach ($tenant->sedes as $sede) {
                $sede->domains()->update(['domain' => $sede->slug.'.'.$data['slug']]);
            }
        }

        $updateData = ['name' => $data['name'], 'plan' => $data['plan'], 'commercial' => $commercial];
        $updateData += array_intersect_key($data, array_flip(['departamento', 'municipio', 'referencia_publica']));
        if (array_key_exists('departamento', $data) && $data['departamento'] !== $tenant->departamento && ! array_key_exists('municipio', $data)) {
            $updateData['municipio'] = null;
        }
        if (isset($data['legal_name'])) {
            $updateData['legal_name'] = $data['legal_name'];
        }
        if (isset($data['nit'])) {
            $updateData['nit'] = $data['nit'];
        }

        $planChanged = $tenant->plan !== $data['plan'] || $tenant->commercial !== $commercial;
        DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($tenant, $commercial, $updateData) {
            Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $tenant->refresh();
            $updateData['commercial'] = SchoolSubscription::prepare(Plan::where('key', $updateData['plan'])->firstOrFail(), $commercial, $tenant);
            $tenant->update($updateData);
        });

        // Si cambio el nombre o el slug, la BD debe renombrarse.
        if ($slugChanged || $nameChanged) {
            $newDbName = TenantDatabaseName::for($tenant->fresh());
            if ($newDbName !== $oldDbName) {
                $this->renameDatabase($tenant, $oldDbName, $newDbName);
            }

            // Las sedes heredan el nombre del colegio en su DB naming.
            foreach ($tenant->sedes as $sede) {
                $oldSedeDb = $sede->getInternal('db_name') ?? TenantDatabaseName::for($sede);
                $newSedeDb = TenantDatabaseName::for($sede->fresh());
                if ($newSedeDb !== $oldSedeDb) {
                    $this->renameDatabase($sede, $oldSedeDb, $newSedeDb);
                }
            }
        }

        // Si cambio el plan, re-sincroniza el RBAC del colegio.
        if ($planChanged) {
            $tenant->run(function (): void {
                (new RbacSeeder)->run();
                app(SchoolRoleSynchronizer::class)->synchronize();
            });
            SchoolSubscription::notifyChanged($tenant);
        }

        PlatformDataChanged::dispatch('colegios', 'updated');

        AuditLogger::platform(
            $request->user(),
            'UPDATE',
            'colegio',
            (string) $tenant->id,
            $before,
            [
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'legal_name' => $tenant->legal_name,
                ...$tenant->only(['departamento', 'municipio', 'referencia_publica']),
                'nit' => $tenant->nit,
                'plan' => $tenant->plan,
                'subscription' => $tenant->commercial,
            ],
            null,
            (string) $tenant->id,
        );

        return response()->json(['colegio' => $this->present($tenant)]);
    }

    private function renameDatabase(Tenant $tenant, string $oldDbName, string $newDbName): void
    {
        $central = DB::connection(config('tenancy.database.central_connection'));

        if ($central->table('pg_database')->where('datname', $newDbName)->exists()) {
            return; // ya renombrada o colision, no hacer nada
        }

        // Cierra conexiones activas a la BD vieja.
        $central->statement(
            'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = ? AND pid <> pg_backend_pid()',
            [$oldDbName],
        );

        $central->statement('ALTER DATABASE "'.$oldDbName.'" RENAME TO "'.$newDbName.'"');

        // Persiste el nuevo nombre para futuros arranques.
        $tenant->setInternal('db_name', $newDbName)->save();
    }

    /** Cambia el estado del colegio (activar / suspender). */
    public function updateStatus(Request $request, string $slug): JsonResponse
    {
        $tenant = $this->findColegio($slug);

        $data = $request->validate([
            'status' => ['required', 'in:active,suspended'],
        ]);

        $prevStatus = $tenant->status;
        $tenant->update(['status' => $data['status']]);

        // El rector conectado reacciona en vivo (expulsion si lo inhabilitaron).
        TenantChanged::dispatch($tenant->id, $data['status'] === 'suspended' ? 'disabled' : 'enabled');
        PlatformDataChanged::dispatch('colegios', $data['status'] === 'suspended' ? 'disabled' : 'enabled');

        AuditLogger::platform(
            $request->user(),
            $data['status'] === 'suspended' ? 'SUSPEND' : 'ENABLE',
            'colegio',
            (string) $tenant->id,
            ['status' => $prevStatus],
            ['status' => $tenant->status],
            null,
            (string) $tenant->id,
        );

        return response()->json(['colegio' => $this->present($tenant)]);
    }

    public function updateMembershipStatus(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'status' => [Rule::requiredIf(! $request->has('billing_date')), 'string', Rule::in([
                Tenant::MEMBERSHIP_ACTIVE, Tenant::MEMBERSHIP_SUSPENDED, Tenant::MEMBERSHIP_PENDING,
            ])],
            'billing_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:0001-01-01'],
        ]);

        [$tenant, $before, $after] = DB::connection(config('tenancy.database.central_connection'))
            ->transaction(function () use ($slug, $data): array {
                $tenant = $this->findColegio($slug, forUpdate: true);
                $before = ['status' => $tenant->membershipStatus(), 'billing_date' => $tenant->billing_date?->toDateString()];
                $after = array_replace($before, $data);

                if ($before['status'] !== $after['status']) {
                    $tenant->membership_status = $after['status'];
                }
                if ($before['billing_date'] !== $after['billing_date']) {
                    $tenant->billing_date = $after['billing_date'];
                }
                if ($tenant->isDirty()) {
                    $tenant->save();
                }

                return [$tenant, $before, $after];
            });

        if ($before !== $after) {
            AuditLogger::platform($request->user(), 'UPDATE', 'colegio.membresia', (string) $tenant->id,
                $before, $after, null, (string) $tenant->id);
            PlatformDataChanged::dispatch('colegios', 'updated');
        }
        if ($before['billing_date'] !== $after['billing_date']) {
            SchoolSubscription::notifyChanged($tenant);
        }

        return response()->json(['colegio' => $this->present($tenant)]);
    }

    /** Cambia el plan del colegio y re-sincroniza su RBAC (aplica el gating). */
    public function updatePlan(Request $request, string $slug): JsonResponse
    {
        $tenant = $this->findColegio($slug);

        $data = $request->validate([
            'plan' => ['required', 'string', 'exists:plans,key'],
        ]);

        abort_unless(in_array($data['plan'], ['estandar', 'premium'], true), 422);
        $commercial = SchoolSubscription::prepare(Plan::where('key', $data['plan'])->where('is_active', true)->firstOrFail(), SchoolSubscription::validate($request), $tenant);

        $prevPlan = $tenant->plan;
        $prevSubscription = $tenant->commercial;
        DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($tenant, $data, $commercial) {
            Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $tenant->refresh();
            $contract = SchoolSubscription::prepare(Plan::where('key', $data['plan'])->firstOrFail(), $commercial, $tenant);
            $tenant->update(['plan' => $data['plan'], 'commercial' => $contract]);
        });

        // Re-siembra spatie del colegio con el nuevo plan (preserva configurables del rector).
        $tenant->run(function (): void {
            (new RbacSeeder)->run();
            app(SchoolRoleSynchronizer::class)->synchronize();
        });

        SchoolSubscription::notifyChanged($tenant);
        PlatformDataChanged::dispatch('colegios', 'updated');

        AuditLogger::platform(
            $request->user(),
            'UPDATE',
            'colegio.plan',
            (string) $tenant->id,
            ['plan' => $prevPlan, 'subscription' => $prevSubscription],
            ['plan' => $tenant->plan, 'subscription' => $tenant->commercial],
            null,
            (string) $tenant->id,
        );

        return response()->json(['colegio' => $this->present($tenant)]);
    }

    /**
     * Consulta (sin invalidar) la contraseña temporal vigente del rector.
     *
     * - 'temporal': el rector aun no la cambio y hay una guardada cifrada ->
     *               se descifra y devuelve (solo al superadmin del panel).
     * - 'changed' : el rector ya inicio sesion y cambio su clave -> la temporal
     *               ya no funciona; el panel debe ofrecer reestablecerla.
     * - 'none'    : no hay clave guardada (colegios anteriores a la columna) o
     *               cayo en una situacion no recuperable; se regenara una nueva.
     */
    public function rectorPassword(string $slug): JsonResponse
    {
        $tenant = $this->findColegio($slug);

        $rectorEmail = null;
        $mustChange = false;
        $tenant->run(function () use (&$rectorEmail, &$mustChange) {
            $rector = User::where('role', 'rector')->orderBy('id')->first();
            if ($rector) {
                $rectorEmail = $rector->email;
                $mustChange = (bool) $rector->must_change_password;
            }
        });

        if ($rectorEmail === null) {
            return response()->json([
                'status' => 'none',
                'rector_email' => null,
                'rector_password' => null,
            ]);
        }

        $stored = $tenant->rector_temporary_password;

        if ($mustChange && $stored !== null) {
            return response()->json([
                'status' => 'temporal',
                'rector_email' => $rectorEmail,
                'rector_password' => $stored,
            ]);
        }

        return response()->json([
            'status' => $mustChange ? 'none' : 'changed',
            'rector_email' => $rectorEmail,
            'rector_password' => null,
        ]);
    }

    /**
     * Regenera la contrasena temporal del rector y la devuelve UNA vez.
     * (Las contrasenas se guardan cifradas: no se puede recuperar la anterior,
     * por eso se genera una nueva.)
     */
    public function resetRectorPassword(string $slug): JsonResponse
    {
        $tenant = $this->findColegio($slug);
        $password = PasswordPolicy::temporary();
        $rectorEmail = null;

        $tenant->run(function () use ($password, &$rectorEmail) {
            $rector = User::where('role', 'rector')->orderBy('id')->first();
            if ($rector) {
                $rector->update([
                    'password' => Hash::make($password),
                    'must_change_password' => true,
                ]);
                $rectorEmail = $rector->email;
            }
        });

        if ($rectorEmail === null) {
            return response()->json(['message' => 'El colegio no tiene un rector.'], 422);
        }

        // Guarda la nueva temporal CIFRADA para poder mostrarla mientras vija.
        $tenant->update(['rector_temporary_password' => $password]);

        return response()->json([
            'colegio' => $this->present($tenant),
            'rector_email' => $rectorEmail,
            // Se muestra una sola vez.
            'rector_password' => $password,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Tenant $tenant): array
    {
        return [
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'legal_name' => $tenant->legal_name,
            'nit' => $tenant->nit,
            'plan' => $tenant->plan,
            'status' => $tenant->status,
            'membership_status' => $tenant->membershipStatus(),
            ...SchoolSubscription::billingSchedule($tenant),
            'subscription' => $tenant->commercial,
            'subdomain' => $tenant->slug.'.'.config('frontend.base_domain'),
            'created_at' => $tenant->created_at?->toIso8601String(),
            ...$tenant->only(['departamento', 'municipio', 'referencia_publica']),
        ];
    }

    private function findColegio(string $slug, bool $forUpdate = false): Tenant
    {
        return Tenant::where('slug', $slug)->where('tipo', '!=', Tenant::TIPO_SEDE)
            ->when($forUpdate, fn ($query) => $query->lockForUpdate())->firstOrFail();
    }
}
