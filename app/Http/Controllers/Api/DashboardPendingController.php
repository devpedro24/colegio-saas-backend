<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Academico\AnoLectivo;
use App\Models\Academico\AsistenciaSolicitud;
use App\Models\Academico\Periodo;
use App\Models\Ingreso\Solicitud;
use App\Models\User;
use App\Services\AttendanceRequestAccess;
use App\Services\PeriodoLifecycleService;
use App\Services\TenantPlanAccess;
use App\Support\OpaqueUrlToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DashboardPendingController extends Controller
{
    public function __invoke(Request $request, TenantPlanAccess $plan): JsonResponse
    {
        $actor = $request->user();
        abort_if($actor->role === 'estudiante' || $actor->hasRole('estudiante'), 403);
        return response()->json(['data' => $this->rows($actor, $plan)])->header('Cache-Control', 'no-store, private');
    }

    public function rows(User $actor, TenantPlanAccess $plan): array
    {
        $rows = [];
        $academic = $plan->has('academico');
        if ($academic && $actor->can('ingreso.ver')) {
            $categories = [];
            if ($actor->can('ingreso.asignar')) {
                $categories['asignar_grupo'] = ['aprobada'];
            }
            if ($actor->can('ingreso.revisar')) {
                $categories['revisar_expediente'] = Solicitud::ESTADOS_POR_REVISAR;
            }
            if ($actor->can('ingreso.decidir')) {
                $categories['decidir_admision'] = ['validada'];
            }
            if ($actor->can('ingreso.revisar') || $actor->can('ingreso.configurar')) {
                $categories['entregar_pin'] = ['pin_pendiente'];
            }
            if ($categories) {
                $counts = Solicitud::porAtender()->whereIn('estado', array_merge(...array_values($categories)))
                    ->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');
                foreach ($categories as $type => $states) {
                    $rows[] = ['tipo' => $type, 'cantidad' => $counts->only($states)->sum()];
                }
            }
        }

        if ($plan->has('asistencia')) {
            if (AttendanceRequestAccess::teacher($actor)) {
                $rows[] = ['tipo' => 'revisar_asistencia', 'cantidad' => AttendanceRequestAccess::teacherInbox($actor)
                    ->where('estado', 'revision_docente')->count()];
            }
            if (AttendanceRequestAccess::approver($actor)) {
                $rows[] = ['tipo' => 'resolver_asistencia', 'cantidad' => AsistenciaSolicitud::where('estado', 'pendiente_aprobacion')->count()];
            }
        }

        if ($academic && $actor->can('academico.anos.gestionar') && $actor->can('academico.periodos.transicionar')
            && ($actor->hasRole('rector') || $actor->esSuperadminPlataforma())) {
            $periods = Periodo::with('anoLectivo:id,nombre')->whereHas('anoLectivo', fn ($q) => $q->where('estado', AnoLectivo::ESTADO_EN_CURSO))
                ->where('estado', Periodo::ESTADO_ABIERTO)->where('reapertura_manual', true)
                ->whereDate('fecha_fin', '<', PeriodoLifecycleService::today())->orderBy('fecha_fin')->orderBy('id')->get();
            foreach ($periods as $period) {
                $rows[] = ['tipo' => 'cerrar_periodo', 'cantidad' => 1,
                    'detalle' => $period->anoLectivo->nombre.' · '.$period->nombre,
                    'ano_token' => OpaqueUrlToken::for('ano-lectivo', $period->ano_lectivo_id),
                    'periodo_token' => OpaqueUrlToken::for('periodo', $period->id)];
            }
        }

        return array_values(array_filter($rows, fn ($row) => $row['cantidad'] > 0));
    }
}
