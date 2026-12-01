<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Academico\AsignacionDocente;
use App\Models\Academico\AsistenciaSolicitud;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

final class AttendanceRequestAccess
{
    public static function teacher(User $actor): bool
    {
        return $actor->hasAnyRole(['docente', 'director_grupo', 'rector', 'coord_academico', 'coord_combinado'])
            && $actor->can('asistencia.correccion.solicitar');
    }

    public static function approver(User $actor): bool
    {
        return $actor->hasAnyRole(['rector', 'secretaria', 'coord_academico', 'coord_combinado'])
            && $actor->can('asistencia.correccion.aprobar');
    }

    public static function supervisesGroups(User $actor): bool
    {
        return $actor->can('asistencia.consultar_grupo')
            && $actor->hasAnyRole(['rector', 'coord_academico', 'coord_combinado']);
    }

    public static function teacherInbox(User $actor): Builder
    {
        $query = AsistenciaSolicitud::query();
        if (! self::supervisesGroups($actor)) {
            $query->whereIn('asignacion_id', AsignacionDocente::where('docente_id', $actor->id)->select('id'));
        }

        return $query;
    }
}
