<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Academico\AsignacionDocente;
use App\Models\Academico\Evento;
use App\Models\Academico\Grupo;
use App\Models\User;
use App\Support\OpaqueUrlToken;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class EventAccess
{
    public function rector(User $user): bool
    {
        return $user->can('eventos.gestionar');
    }

    public function teacher(User $user): bool
    {
        return $user->can('eventos.publicar_asignados');
    }

    public function unrestricted(): bool
    {
        // Publication scope is always assignment-bound for teachers.
        return false;
    }

    public function groupIds(User $user): array
    {
        if ($this->teacher($user)) {
            return AsignacionDocente::where('docente_id', $user->id)
                ->whereHas('anoLectivo', fn ($q) => $q->whereNotIn('estado', ['cerrado', 'archivado']))
                ->pluck('grupo_id')->unique()->all();
        }
        if (Schema::hasTable('matriculas')) {
            return DB::table('matriculas')->where('estudiante_id', $user->id)->where('estado', 'activa')->pluck('grupo_id')->all();
        }

        return [];
    }

    public function visible(User $user): Builder
    {
        $query = Evento::query();
        if ($this->rector($user)) {
            return $query->where(fn ($scope) => $scope->where('estado', 'publicado')
                ->orWhere('created_by', $user->id));
        }
        $groups = $this->groupIds($user);

        return $query->where(fn ($q) => $q->where('estado', 'publicado')->orWhere('created_by', $user->id))
            ->where(function ($query) use ($groups, $user) {
            $query->where('institucional', true)->orWhere('created_by', $user->id)
                ->orWhereHas('grupos', fn ($q) => $q->whereIn('grupos.id', $groups));
        });
    }

    public function notices(User $user): array
    {
        $avisos = $this->visible($user)
            ->where('institucional', true)->where('categoria', 'aviso')->where('estado', 'publicado')
            ->orderByRaw('COALESCE(publicado_en, created_at) DESC')->orderByDesc('id')->limit(3)
            ->get(['id', 'titulo', 'descripcion']);

        return $avisos->map(fn (Evento $aviso) => [
            'url_token' => OpaqueUrlToken::for('evento', $aviso->id),
            'titulo' => $aviso->titulo,
            'resumen' => Str::limit(Str::squish($aviso->descripcion ?? ''), 140),
        ])->all();
    }

    public function upcoming(User $user): array
    {
        $now = now(tenant()->zonaHorariaInstitucional());
        $today = $now->toDateString();
        $events = $this->visible($user)
            ->where('estado', 'publicado')
            ->where(fn ($dates) => $dates->where('fecha', '>', $today)
                ->orWhere(fn ($day) => $day->where('fecha', $today)
                    ->where(fn ($time) => $time->whereNull('hora_inicio')
                        ->orWhere('hora_inicio', '>=', $now->toTimeString()))))
            ->orderBy('fecha')->orderByRaw('CASE WHEN hora_inicio IS NULL THEN 0 ELSE 1 END')
            ->orderBy('hora_inicio')->orderBy('id')->limit(3)
            ->get(['id', 'titulo', 'fecha', 'hora_inicio', 'categoria']);

        return $events->map(fn (Evento $event) => [
            'url_token' => OpaqueUrlToken::for('evento', $event->id),
            'titulo' => $event->titulo, 'fecha' => $event->fecha,
            'hora_inicio' => $event->hora_inicio, 'categoria' => $event->categoria,
        ])->all();
    }

    public function authorizeWrite(User $user, array $data, ?Evento $event = null): void
    {
        $manager = $this->rector($user);
        abort_if($event && ! $manager && $event->created_by != $user->id, 403, 'Solo puedes editar tus propios eventos.');
        abort_if($event?->institucional && ! $user->can('eventos.publicar_institucional'), 403, 'No tienes permiso para modificar eventos institucionales.');
        if ($data['institucional']) {
            abort_unless($user->can('eventos.publicar_institucional'), 403, 'No tienes permiso para publicar para todo el colegio.');
            abort_if(! empty($data['grupo_ids']) || ! empty($data['materia_id']), 422, 'Un evento institucional no se restringe a grupos o asignaturas.');

            return;
        }
        abort_unless($manager || $this->teacher($user), 403, 'No tienes permiso para publicar eventos.');
        $groups = array_unique($data['grupo_ids'] ?? []);
        abort_if($groups === [], 422, 'Selecciona al menos un grupo.');
        abort_unless(Grupo::where('estado', 'activo')->whereIn('id', $groups)->count() === count($groups), 422, 'Selecciona grupos activos de este colegio.');
        if (! $manager) {
            $authorized = AsignacionDocente::where('docente_id', $user->id)
                ->when(! empty($data['materia_id']), fn ($q) => $q->where('materia_id', $data['materia_id']))
                ->whereHas('anoLectivo', fn ($q) => $q->whereNotIn('estado', ['cerrado', 'archivado']))
                ->whereIn('grupo_id', $groups)->distinct()->pluck('grupo_id')->all();
            abort_if(count(array_diff($groups, $authorized)) > 0, 403, 'Solo puedes publicar en los grupos y asignaturas que tienes asignados.');
        }
    }
}
