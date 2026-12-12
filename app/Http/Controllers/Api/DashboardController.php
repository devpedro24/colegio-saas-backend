<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Academico\AsistenciaController;
use App\Http\Controllers\Api\Academico\AulaController;
use App\Http\Controllers\Api\Academico\DirectorGrupoController;
use App\Http\Controllers\Controller;
use App\Models\Academico\AnoLectivo;
use App\Models\Academico\Grupo;
use App\Models\Academico\Nivel;
use App\Models\Plan;
use App\Models\PlatformDemoRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\DashboardCache;
use App\Services\EventAccess;
use App\Services\TenantPlanAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DashboardController extends Controller
{
    public function school(Request $request, TenantPlanAccess $plan, EventAccess $events): JsonResponse
    {
        $school = tenant();
        abort_unless($school, 404);
        $actor = $request->user();
        $today = CarbonImmutable::now($school->zonaHorariaInstitucional())->startOfDay();
        $audience = [$actor->role, $actor->getRoleNames()->sort()->values()->all(),
            $actor->esSuperadminPlataforma(), $plan->effectivePermissions($actor), $plan->features(), $today->toDateString()];

        $data = DashboardCache::remember((string) $school->getTenantKey(), (string) $actor->getKey(), $audience, function () use ($request, $actor, $plan, $events, $today) {
            $student = $actor->role === 'estudiante' || $actor->hasRole('estudiante');
            $leader = ! $student && ($actor->hasAnyRole(['rector', 'administrador', 'admin']) || $actor->esSuperadminPlataforma());
            $teacher = $actor->hasAnyRole(['docente', 'director_grupo']);
            $academic = $plan->has('academico');

            $data = ['eventos' => $events->upcoming($actor)];
            if (! $student) {
                $data['pendientes'] = app(DashboardPendingController::class)->rows($actor, $plan);
                if ($actor->can('portal.acceder')) {
                    $data['avisos'] = $events->notices($actor);
                }
                if ($academic && $actor->can('ingreso.ver')) {
                    $data['matriculas'] = app(IngresoController::class)->dashboardCounts();
                }
            }
            if ($plan->has('asistencia')) {
                $attendance = app(AsistenciaController::class)->weeklyTrend($actor, $today);
                if ($attendance !== null) {
                    $data['asistencia'] = $attendance;
                }
            }
            if ($leader) {
                $data['cifras'] = $this->schoolFigures();
            } else {
                if ($academic && $plan->has('aula') && ($teacher || $student)
                    && $actor->canAny(['aula.ver_todas', 'aula.ver_asignadas', 'aula.ver_propias'])) {
                    $data['clases'] = app(AulaController::class)->catalogData($request, preview: true);
                }
                if ($academic && $teacher) {
                    $data['grupos_dirigidos'] = app(DirectorGrupoController::class)->directedGroups($actor);
                }
                if (! $student && $actor->can('academico.anos.gestionar')) {
                    $year = AnoLectivo::where('estado', 'en_curso')->first(['nombre', 'fecha_inicio', 'fecha_fin']);
                    $data['ano'] = $year ? ['nombre' => $year->nombre, 'inicio' => $year->fecha_inicio->toDateString(),
                        'fin' => $year->fecha_fin->toDateString()] : null;
                }
                if (! $student) {
                    $data['actividad'] = app(NotificationRecordController::class)->preview($request);
                }
            }

            return $data;
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }

    private function schoolFigures(): array
    {
        $year = AnoLectivo::where('estado', AnoLectivo::ESTADO_EN_CURSO)->value('id');
        $levels = collect();
        $groups = 0;
        if ($year !== null) {
            $counts = DB::table('matriculas as ma')
                ->join('users as u', 'u.id', '=', 'ma.estudiante_id')
                ->join('grupos as g', 'g.id', '=', 'ma.grupo_id')
                ->join('grados as gr', 'gr.id', '=', 'g.grado_id')
                ->where('ma.ano_lectivo_id', $year)->where('ma.estado', 'activa')
                ->where('u.status', User::STATUS_ACTIVE)->whereNull('u.deleted_at')
                ->groupBy('gr.nivel_id')->selectRaw('gr.nivel_id, count(*) as estudiantes');
            $levels = Nivel::withTrashed()->leftJoinSub($counts, 'c', 'c.nivel_id', '=', 'niveles.id')
                ->where('niveles.ano_lectivo_id', $year)
                ->where(fn ($q) => $q->whereNotNull('c.estudiantes')->orWhere(fn ($q) =>
                    $q->whereNull('niveles.deleted_at')->where('niveles.estado', Nivel::ESTADO_ACTIVO)))
                ->orderBy('niveles.id')->get(['niveles.nombre', 'c.estudiantes'])
                ->map(fn ($level) => ['nombre' => $level->nombre, 'cantidad' => (int) $level->estudiantes]);
            $groups = Grupo::where('ano_lectivo_id', $year)->where('estado', Grupo::ESTADO_ACTIVO)->count();
        }

        return ['estudiantes' => $levels->sum('cantidad'), 'niveles' => $levels->values()->all(), 'grupos' => $groups,
            'docentes' => User::role('docente')->where('status', User::STATUS_ACTIVE)->count()];
    }

    public function platform(): JsonResponse
    {
        $data = DashboardCache::remember(null, 'platform', [], function () {
            $schools = Tenant::where('tipo', '!=', Tenant::TIPO_SEDE);
            $counts = (clone $schools)->toBase()->groupBy('status', 'plan')->selectRaw('status, plan, count(*) as cantidad')->get();
            $plans = Plan::orderBy('name')->get(['key', 'name', 'is_active']);
            $byPlan = $counts->groupBy('plan')->map->sum('cantidad');
            $pendingDemos = PlatformDemoRequest::whereNull('reviewed_at')->count();

            return ['total' => $counts->sum('cantidad'), 'activos' => $counts->where('status', 'active')->sum('cantidad'),
                'configurando' => $counts->whereIn('status', ['configuring', 'provisioning'])->sum('cantidad'),
                'planes_activos' => $plans->where('is_active', true)->count(),
                'pendientes' => $pendingDemos > 0 ? [['tipo' => 'revisar_demo', 'cantidad' => $pendingDemos]] : [],
                'planes' => $plans->map(fn ($p) => ['key' => $p->key, 'nombre' => $p->name, 'cantidad' => (int) $byPlan->get($p->key, 0)])->all(),
                'recientes' => $schools->orderByDesc('created_at')->orderBy('slug')->limit(4)->get(['name', 'slug'])
                    ->map(fn ($s) => ['nombre' => $s->name, 'slug' => $s->slug])->all()];
        });

        return response()->json(['data' => $data])->header('Cache-Control', 'no-store, private');
    }
}
