<?php

declare(strict_types=1);

namespace App\Rbac;

/**
 * Matriz de permisos (RBAC de 3 capas), fiel a la documentacion
 * (Arquitectura/_Globales/06 - Matriz de Permisos.md).
 *
 * Catálogo CERRADO de roles base y permisos: el colegio no crea acciones nuevas.
 * Puede crear roles ADICIONALES limitados por el plan, que complementan el rol
 * principal y usan únicamente estos permisos existentes. En los roles base
 * solo activa/desactiva celdas marcadas como configurables.
 *
 *   - estructural (structural): otorgado y BLOQUEADO (no se puede quitar).
 *     El valor de la celda es el nivel de acceso (crud/editar/ver/reportar/
 *     aprobar/c/auto) que se muestra en la UI.
 *   - configurable (cfg / cfg_on): el colegio decide si lo permite. Default
 *     OFF salvo 'cfg_on'. Es lo unico editable desde el frontend.
 *   - denegado (denied): el rol no aparece en la celda -> sin permiso, bloqueado.
 *
 * NOTA: este es un subconjunto representativo de la matriz (7 modulos) para
 * validar el modelo end-to-end. Ampliar = agregar mas entradas a PERMISSIONS.
 */
class PermissionMatrix
{
    /** Marcas de configurable en las celdas. */
    public const CONFIGURABLE = 'cfg';        // configurable, por defecto OFF

    public const CONFIGURABLE_ON = 'cfg_on';  // configurable, por defecto ON

    /** Niveles estructurales (otorgado y bloqueado). */
    public const STRUCTURAL_LEVELS = ['crud', 'editar', 'ver', 'reportar', 'aprobar', 'c', 'auto'];

    /**
     * Roles del tenant (clave interna => etiqueta por defecto).
     * ROL-01 (Superadministrador) es de plataforma, no es rol de tenant.
     * ROL-10 (Sistema) y ROL-11 (Admin Tecnico) no llevan columna (D-07).
     */
    public const ROLES = [
        'rector' => 'Rector / Administrador del Colegio',            // ROL-02
        'coord_academico' => 'Coordinador Academico',                // ROL-03
        'coord_convivencia' => 'Coordinador de Convivencia',         // ROL-04
        'coord_combinado' => 'Coordinador Academico y de Convivencia', // ROL-05
        'secretaria' => 'Secretaria Academica',                      // ROL-06
        'docente' => 'Docente',                                      // ROL-07
        'director_grupo' => 'Director de Grupo',                     // ROL-08 (complemento)
        'estudiante' => 'Estudiante',                               // ROL-09; sin cuenta de acudiente
        'personal_apoyo' => 'Personal de Apoyo',                     // ROL-12
    ];

    /**
     * Definicion de permisos. Cada permiso: key, module, action y `cells`
     * (rol => valor de celda). Un rol ausente de `cells` = denegado.
     *
     * @return list<array{key:string,module:string,action:string,cells:array<string,string>}>
     */
    public static function permissions(): array
    {
        return [
            ['key' => 'config.correo', 'module' => 'Configuracion del Colegio', 'action' => 'Configurar el correo remitente del colegio', 'cells' => ['rector' => 'editar']],
            ['key' => 'ingreso.configurar', 'module' => 'Ingreso estudiantil', 'action' => 'Configurar campañas y requisitos', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'ingreso.ver', 'module' => 'Ingreso estudiantil', 'action' => 'Consultar solicitudes y documentos privados', 'feature' => 'academico', 'cells' => ['rector' => 'ver', 'secretaria' => self::CONFIGURABLE, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'ingreso.revisar', 'module' => 'Ingreso estudiantil', 'action' => 'Revisar documentos y pedir correcciones', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'ingreso.correos.revisar', 'module' => 'Ingreso estudiantil', 'action' => 'Confirmar entregas y autorizar reenvíos de matrícula', 'feature' => 'academico', 'cells' => ['rector' => 'aprobar', 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'ingreso.decidir', 'module' => 'Ingreso estudiantil', 'action' => 'Aprobar, rechazar o poner en espera solicitudes', 'feature' => 'academico', 'cells' => ['rector' => 'aprobar', 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'ingreso.cambiar_grado', 'module' => 'Ingreso estudiantil', 'action' => 'Aprobar un grado diferente al solicitado', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'ingreso.asignar', 'module' => 'Ingreso estudiantil', 'action' => 'Asignar grupos y confirmar matrículas', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'secretaria' => self::CONFIGURABLE, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            // ---- Configuracion del Colegio (todo Rector, estructural) ----
            ['key' => 'config.identidad', 'module' => 'Configuracion del Colegio', 'action' => 'Configurar logo, NIT, MEN', 'cells' => ['rector' => 'editar']],
            ['key' => 'config.calendario', 'module' => 'Configuracion del Colegio', 'action' => 'Definir periodos lectivos', 'cells' => ['rector' => 'editar']],
            ['key' => 'config.jornadas', 'module' => 'Configuracion del Colegio', 'action' => 'Configurar jornadas y bloques', 'cells' => ['rector' => 'editar']],
            ['key' => 'config.modelo_pedagogico', 'module' => 'Configuracion del Colegio', 'action' => 'Configurar modelo pedagogico por nivel', 'cells' => ['rector' => 'editar']],
            ['key' => 'config.escala_valorativa', 'module' => 'Configuracion del Colegio', 'action' => 'Configurar escala valorativa', 'cells' => ['rector' => 'editar']],
            ['key' => 'config.metodo_aprobacion', 'module' => 'Configuracion del Colegio', 'action' => 'Configurar metodo de aprobacion y nota minima', 'cells' => ['rector' => 'editar']],

            // ---- Academico (Fase 1 Bloque A): años lectivos, periodos y configuracion ----
            ['key' => 'academico.anos.gestionar', 'module' => 'Académico', 'action' => 'Gestionar años lectivos', 'cells' => ['rector' => 'crud', 'coord_academico' => 'crud', 'coord_combinado' => 'crud']],
            ['key' => 'academico.anos.transicionar', 'module' => 'Académico', 'action' => 'Iniciar o cerrar años lectivos', 'cells' => ['rector' => 'editar']],
            ['key' => 'academico.periodos.transicionar', 'module' => 'Académico', 'action' => 'Abrir, cerrar o reabrir períodos académicos', 'cells' => ['rector' => 'editar']],
            ['key' => 'academico.configurar', 'module' => 'Académico', 'action' => 'Configurar parámetros académicos', 'cells' => ['rector' => 'editar', 'coord_academico' => 'editar', 'coord_combinado' => 'editar']],

            // ---- Academico (Fase 1 Bloque B): jerarquía organizacional ----
            // Sede→Jornada→Nivel→Grado→Grupo + bloques horarios + espacios físicos.
            ['key' => 'academico.estructura.gestionar', 'module' => 'Académico', 'action' => 'Gestionar la estructura organizacional', 'cells' => ['rector' => 'crud', 'coord_academico' => 'crud', 'coord_combinado' => 'crud']],
            ['key' => 'academico.plan_estudios.gestionar', 'module' => 'Académico', 'action' => 'Gestionar el plan de estudios', 'cells' => ['rector' => 'crud', 'coord_academico' => 'crud', 'coord_combinado' => 'crud']],
            ['key' => 'academico.matriculas.gestionar', 'module' => 'Académico', 'action' => 'Gestionar matrículas', 'cells' => ['rector' => 'crud', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.corregir', 'module' => 'Académico', 'action' => 'Corregir grado o grupo de un estudiante matriculado', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.recomendar_promocion', 'module' => 'Académico', 'action' => 'Registrar la recomendación de promoción anticipada', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.emitir_constancia_promocion', 'module' => 'Académico', 'action' => 'Emitir constancias de promoción anticipada', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.emitir_constancia_estudio', 'module' => 'Académico', 'action' => 'Emitir constancias de estudio', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.emitir_certificado_final', 'module' => 'Académico', 'action' => 'Emitir certificados finales de notas', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.decidir_promocion', 'module' => 'Académico', 'action' => 'Registrar la decisión del Consejo Directivo sobre promoción anticipada', 'feature' => 'academico', 'cells' => ['rector' => 'editar']],
            ['key' => 'academico.matriculas.rectificar', 'module' => 'Académico', 'action' => 'Rectificar un movimiento de grado o grupo', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.registrar_externas', 'module' => 'Académico', 'action' => 'Registrar definitivas de otro colegio', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.proponer_equivalencias', 'module' => 'Académico', 'action' => 'Proponer equivalencias en la materia y grupo asignados', 'feature' => 'academico', 'cells' => ['docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON]],
            ['key' => 'academico.matriculas.aprobar_equivalencias', 'module' => 'Académico', 'action' => 'Aprobar equivalencias de resultados certificados', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.reconocer_equivalencias_internas', 'module' => 'Académico', 'action' => 'Reconocer equivalencias internas por cambio de grado', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.rectificar_equivalencias', 'module' => 'Académico', 'action' => 'Rectificar una equivalencia aprobada con soporte', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.rectificar_valoraciones', 'module' => 'Académico', 'action' => 'Rectificar una valoración institucional aprobada con soporte', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.elegir_definitiva', 'module' => 'Académico', 'action' => 'Elegir la definitiva entre el colegio y el certificado', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.autorizar_definitiva_cerrada', 'module' => 'Académico', 'action' => 'Autorizar una definitiva individual en un periodo cerrado', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.registrar_valoraciones', 'module' => 'Académico', 'action' => 'Registrar valoraciones de ingreso', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.matriculas.aprobar_valoraciones', 'module' => 'Académico', 'action' => 'Aprobar valoraciones de ingreso', 'feature' => 'academico', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'eventos.gestionar', 'module' => 'Académico', 'action' => 'Gestionar todos los eventos del colegio', 'cells' => ['rector' => 'crud', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'eventos.correos.revisar', 'module' => 'Académico', 'action' => 'Revisar y autorizar el reenvío de correos de Eventos', 'feature' => 'comunicacion_basica', 'cells' => ['rector' => 'aprobar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'docente' => self::CONFIGURABLE]],
            ['key' => 'eventos.configurar', 'module' => 'Académico', 'action' => 'Configurar eventos', 'cells' => ['rector' => 'editar']],
            ['key' => 'eventos.publicar_institucional', 'module' => 'Académico', 'action' => 'Publicar eventos institucionales', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'eventos.publicar_asignados', 'module' => 'Académico', 'action' => 'Publicar eventos para grupos asignados', 'cells' => ['rector' => 'editar', 'docente' => 'editar']],
            // La carga genérica crea un archivo descargable sin asociarlo a un módulo.
            // Se reserva al rector hasta que exista una política de propiedad por recurso.
            ['key' => 'archivos.subir', 'module' => 'Archivos', 'action' => 'Subir archivos institucionales', 'cells' => ['rector' => 'editar']],

            // ---- Usuarios y Roles ----
            ['key' => 'usuarios.gestionar', 'module' => 'Usuarios y Roles', 'action' => 'Crear / editar / desactivar usuarios', 'cells' => ['rector' => 'crud']],
            ['key' => 'estudiantes.egreso.gestionar', 'module' => 'Usuarios y Roles', 'action' => 'Marcar manualmente estudiantes que no continúan como egresados', 'cells' => ['rector' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'estudiantes.reincorporacion.autorizar', 'module' => 'Usuarios y Roles', 'action' => 'Autorizar el regreso de estudiantes egresados', 'feature' => 'academico', 'cells' => ['rector' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'usuarios.asignar_roles', 'module' => 'Usuarios y Roles', 'action' => 'Asignar roles', 'cells' => ['rector' => 'editar']],
            ['key' => 'usuarios.ajustar_permisos', 'module' => 'Usuarios y Roles', 'action' => 'Ajustar permisos configurables', 'cells' => ['rector' => 'editar']],

            // ---- Notas y Consolidados ----
            ['key' => 'notas.resultados_area.gestionar', 'module' => 'Notas y Consolidados', 'action' => 'Registrar, corregir y anular resultados manuales de área por grupo y período', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'notas.resultados_anuales.gestionar', 'module' => 'Notas y Consolidados', 'action' => 'Registrar, corregir y anular resultados manuales anuales de materia y área', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'academico.preinformes.ver', 'module' => 'Notas y Consolidados', 'action' => 'Consultar configuración de preinformes', 'feature' => 'preinformes', 'cells' => ['rector' => 'ver', 'coord_academico' => self::CONFIGURABLE_ON, 'coord_combinado' => self::CONFIGURABLE_ON]],
            ['key' => 'academico.preinformes.gestionar', 'module' => 'Notas y Consolidados', 'action' => 'Crear, editar y eliminar preinformes del período', 'feature' => 'preinformes', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'notas.planilla.configurar', 'module' => 'Notas y Consolidados', 'action' => 'Configurar porcentajes de actividades en planillas autorizadas', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'notas.actividades.crear', 'module' => 'Notas y Consolidados', 'action' => 'Crear actividades en planillas autorizadas', 'cells' => ['rector' => 'c', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'notas.actividades.editar', 'module' => 'Notas y Consolidados', 'action' => 'Editar actividades en planillas autorizadas', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'notas.actividades.eliminar', 'module' => 'Notas y Consolidados', 'action' => 'Eliminar actividades sin calificaciones en planillas autorizadas', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'notas.registrar_materia_asignada', 'module' => 'Notas y Consolidados', 'action' => 'Registrar/editar notas en materia asignada', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'docente' => 'editar', 'director_grupo' => 'editar']],
            ['key' => 'notas.editar_no_dicta', 'module' => 'Notas y Consolidados', 'action' => 'Editar notas de materias que no dicta', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'director_grupo' => self::CONFIGURABLE]],
            ['key' => 'notas.editar_despues_cierre', 'module' => 'Notas y Consolidados', 'action' => 'Editar notas despues del cierre', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'docente' => self::CONFIGURABLE, 'director_grupo' => self::CONFIGURABLE]],
            ['key' => 'notas.ver_consolidado_grupo', 'module' => 'Notas y Consolidados', 'action' => 'Ver consolidado del grupo dirigido', 'cells' => ['rector' => 'ver', 'coord_academico' => 'ver', 'coord_combinado' => 'ver', 'director_grupo' => 'ver']],
            ['key' => 'notas.ver_consolidado_todos', 'module' => 'Notas y Consolidados', 'action' => 'Ver consolidado de todos los grupos', 'cells' => ['rector' => 'ver', 'coord_academico' => 'ver', 'coord_combinado' => 'ver']],
            ['key' => 'notas.ver_propias', 'module' => 'Notas y Consolidados', 'action' => 'Ver notas propias / del estudiante asociado', 'cells' => ['rector' => 'ver', 'coord_academico' => 'ver', 'coord_combinado' => 'ver', 'secretaria' => self::CONFIGURABLE, 'estudiante' => 'ver']],
            ['key' => 'boletines.politica.gestionar', 'module' => 'Boletines', 'action' => 'Configurar observación final y edición docente de indicadores', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'boletines.observaciones.gestionar', 'module' => 'Boletines', 'action' => 'Registrar observaciones de boletín por estudiante y período', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE, 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON]],
            ['key' => 'boletines.observaciones.aprobar', 'module' => 'Boletines', 'action' => 'Aprobar observaciones antes de emitir boletines', 'cells' => ['rector' => 'aprobar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'boletines.plantillas.ver', 'module' => 'Boletines', 'action' => 'Consultar plantilla base y vista previa de diseños de boletín', 'cells' => ['rector' => 'ver', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON]],
            ['key' => 'boletines.plantillas.gestionar', 'module' => 'Boletines', 'action' => 'Diseñar y publicar plantillas personalizadas de boletín', 'feature' => 'boletines_personalizables', 'cells' => ['rector' => 'editar']],
            ['key' => 'boletines.emisiones.ver', 'module' => 'Boletines', 'action' => 'Consultar expedientes y PDF de boletines', 'cells' => ['rector' => 'ver', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON]],
            ['key' => 'boletines.grupo.ver', 'module' => 'Boletines', 'action' => 'Consultar boletín completo de estudiantes de grupos asignados, sin emitirlo', 'cells' => ['docente' => 'ver', 'director_grupo' => 'ver']],
            ['key' => 'boletines.emisiones.preparar', 'module' => 'Boletines', 'action' => 'Generar boletines y archivar sus PDF', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON]],
            ['key' => 'boletines.emisiones.aprobar', 'module' => 'Boletines', 'action' => 'Aprobar y generar el PDF de un boletín individual', 'cells' => ['rector' => 'aprobar']],
            ['key' => 'boletines.emisiones.publicar', 'module' => 'Boletines', 'action' => 'Publicar un boletín generado al estudiante', 'cells' => ['rector' => 'aprobar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON]],
            ['key' => 'indicadores.configurar', 'module' => 'Indicadores', 'action' => 'Configurar el alcance por grado o grupo y la edición docente', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'indicadores.base.gestionar', 'module' => 'Indicadores', 'action' => 'Gestionar indicadores por grado o grupo', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'indicadores.grupo.ver', 'module' => 'Indicadores', 'action' => 'Consultar indicadores de materias y grupos asignados', 'cells' => ['docente' => 'ver', 'director_grupo' => 'ver']],
            ['key' => 'indicadores.grupo.editar', 'module' => 'Indicadores', 'action' => 'Crear y editar indicadores de materias y grupos asignados', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'docente' => self::CONFIGURABLE, 'director_grupo' => self::CONFIGURABLE]],
            ['key' => 'notas.coordinar_cierre_periodo', 'module' => 'Notas y Consolidados', 'action' => 'Coordinar cierre de periodo', 'cells' => ['rector' => 'editar', 'coord_academico' => 'editar', 'coord_combinado' => 'editar']],
            ['key' => 'notas.gestionar_nivelaciones', 'module' => 'Notas y Consolidados', 'action' => 'Gestionar nivelaciones / habilitaciones', 'cells' => ['rector' => 'editar', 'coord_academico' => 'editar', 'coord_combinado' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON]],

            // ---- Aula (plan Estándar/Premium, revocable por matriz) ----
            ['key' => 'aula.ver_todas', 'module' => 'Aula', 'action' => 'Consultar aulas de todos los grupos', 'feature' => 'aula', 'cells' => ['rector' => 'ver', 'coord_academico' => self::CONFIGURABLE_ON, 'coord_combinado' => self::CONFIGURABLE_ON]],
            ['key' => 'aula.ver_asignadas', 'module' => 'Aula', 'action' => 'Consultar aulas de materias asignadas', 'feature' => 'aula', 'cells' => ['docente' => 'ver', 'director_grupo' => 'ver']],
            ['key' => 'aula.ver_propias', 'module' => 'Aula', 'action' => 'Consultar aulas de matrícula propia', 'feature' => 'aula', 'cells' => ['estudiante' => 'ver']],
            ['key' => 'aula.recursos.gestionar', 'module' => 'Aula', 'action' => 'Crear, editar y publicar recursos en aulas autorizadas', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.contenido.crear', 'module' => 'Aula', 'action' => 'Crear secciones y recursos', 'feature' => 'aula', 'cells' => ['rector' => 'c', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.contenido.editar', 'module' => 'Aula', 'action' => 'Editar secciones y recursos', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.correos.revisar', 'module' => 'Aula', 'action' => 'Revisar y autorizar el reenvío de correos de Aula', 'feature' => 'aula', 'cells' => ['rector' => 'aprobar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'docente' => self::CONFIGURABLE]],
            ['key' => 'aula.contenido.publicar', 'module' => 'Aula', 'action' => 'Publicar y ocultar contenido para estudiantes', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.contenido.archivar', 'module' => 'Aula', 'action' => 'Archivar recursos', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.contenido.eliminar', 'module' => 'Aula', 'action' => 'Eliminar secciones y recursos de forma recuperable', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.contenido.restaurar', 'module' => 'Aula', 'action' => 'Restaurar secciones y recursos eliminados', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.archivos.gestionar', 'module' => 'Aula', 'action' => 'Subir y quitar archivos de recursos', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.planilla.vincular', 'module' => 'Aula', 'action' => 'Vincular actividades del Aula con Planillas', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.entregas.calificar', 'module' => 'Aula', 'action' => 'Revisar y calificar entregas de aulas autorizadas', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.entregas.enviar', 'module' => 'Aula', 'action' => 'Enviar tareas propias', 'feature' => 'aula', 'cells' => ['estudiante' => 'editar']],
            ['key' => 'aula.evaluaciones.gestionar', 'module' => 'Aula', 'action' => 'Crear y publicar cuestionarios en aulas autorizadas', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.evaluaciones.calificar', 'module' => 'Aula', 'action' => 'Revisar y calificar respuestas de cuestionarios', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'director_grupo' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.evaluaciones.responder', 'module' => 'Aula', 'action' => 'Responder cuestionarios propios', 'feature' => 'aula', 'cells' => ['estudiante' => 'editar']],
            ['key' => 'aula.intentos.reactivar', 'module' => 'Aula', 'action' => 'Reactivar intentos de evaluación bloqueados', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'docente' => self::CONFIGURABLE_ON, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'aula.configurar', 'module' => 'Aula', 'action' => 'Configurar políticas institucionales del Aula', 'feature' => 'aula', 'cells' => ['rector' => 'editar']],
            ['key' => 'aula.apariencia.configurar', 'module' => 'Aula', 'action' => 'Configurar colores de períodos y preinformes del Aula', 'feature' => 'aula_colores', 'cells' => ['rector' => 'editar']],
            ['key' => 'aula.duplicar', 'module' => 'Aula', 'action' => 'Copiar aulas y materiales a otro año lectivo', 'feature' => 'aula', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],

            // ---- Asistencia ----
            ['key' => 'asistencia.registrar_clases', 'module' => 'Asistencia', 'action' => 'Registrar asistencia en sus clases', 'feature' => 'asistencia', 'cells' => ['rector' => 'editar', 'docente' => 'editar', 'director_grupo' => 'editar']],
            ['key' => 'asistencia.consultar_grupo', 'module' => 'Asistencia', 'action' => 'Consultar asistencia del grupo dirigido', 'feature' => 'asistencia', 'cells' => ['rector' => 'ver', 'coord_academico' => 'ver', 'coord_combinado' => 'ver', 'director_grupo' => 'ver']],
            ['key' => 'asistencia.consultar_propia', 'module' => 'Asistencia', 'action' => 'Consultar asistencia propia / del estudiante', 'feature' => 'asistencia', 'cells' => ['rector' => 'ver', 'coord_academico' => 'ver', 'coord_convivencia' => 'ver', 'coord_combinado' => 'ver', 'secretaria' => 'ver', 'estudiante' => 'ver']],
            ['key' => 'asistencia.configurar_politica', 'module' => 'Asistencia', 'action' => 'Configurar umbrales de inasistencia', 'feature' => 'asistencia', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'asistencia.justificar_propia', 'module' => 'Asistencia', 'action' => 'Presentar justificación de inasistencias propias', 'feature' => 'asistencia', 'cells' => ['estudiante' => 'c']],
            ['key' => 'asistencia.correccion.solicitar', 'module' => 'Asistencia', 'action' => 'Solicitar corrección de inasistencias de sus clases', 'feature' => 'asistencia', 'cells' => ['rector' => 'c', 'docente' => 'c', 'director_grupo' => 'c', 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'asistencia.correccion.aprobar', 'module' => 'Asistencia', 'action' => 'Aprobar o rechazar correcciones de inasistencia', 'feature' => 'asistencia', 'cells' => ['rector' => 'aprobar', 'secretaria' => self::CONFIGURABLE, 'coord_academico' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],

            // ---- Convivencia y Observador ----
            ['key' => 'observador.registrar_academico', 'module' => 'Convivencia y Observador', 'action' => 'Registrar observacion academica en su materia', 'cells' => ['rector' => 'editar', 'docente' => 'editar', 'director_grupo' => 'editar']],
            ['key' => 'observador.anotacion_grupo', 'module' => 'Convivencia y Observador', 'action' => 'Anotacion disciplinaria en grupo dirigido', 'cells' => ['rector' => 'editar', 'coord_convivencia' => 'editar', 'coord_combinado' => 'editar', 'director_grupo' => 'editar']],
            ['key' => 'observador.anotacion_cualquiera', 'module' => 'Convivencia y Observador', 'action' => 'Anotacion en cualquier estudiante', 'cells' => ['rector' => 'editar', 'coord_convivencia' => 'editar', 'coord_combinado' => 'editar']],
            ['key' => 'convivencia.definir_sanciones', 'module' => 'Convivencia y Observador', 'action' => 'Definir sanciones formales', 'cells' => ['rector' => 'editar', 'coord_convivencia' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE]],
            ['key' => 'convivencia.reportes', 'module' => 'Convivencia y Observador', 'action' => 'Generar reportes de convivencia', 'cells' => ['rector' => 'ver', 'coord_convivencia' => 'reportar', 'coord_combinado' => 'reportar']],

            // ---- Comunicaciones y Portal ----
            ['key' => 'comunicados.enviar_colegio', 'module' => 'Comunicaciones y Portal', 'action' => 'Enviar comunicado al colegio entero', 'cells' => ['rector' => 'editar', 'coord_academico' => self::CONFIGURABLE, 'coord_convivencia' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
            ['key' => 'portal.acceder', 'module' => 'Comunicaciones y Portal', 'action' => 'Acceder al portal', 'cells' => ['rector' => 'ver', 'coord_academico' => 'ver', 'coord_convivencia' => 'ver', 'coord_combinado' => 'ver', 'secretaria' => 'ver', 'docente' => 'ver', 'director_grupo' => 'ver', 'estudiante' => self::CONFIGURABLE, 'personal_apoyo' => 'ver']],

            // ---- Auditoria ----
            ['key' => 'auditoria.logs_tenant', 'module' => 'Auditoria', 'action' => 'Acceder a logs del tenant', 'cells' => ['rector' => 'ver']],
            ['key' => 'auditoria.historial_registro', 'module' => 'Auditoria', 'action' => 'Ver historial de cambios de un registro', 'cells' => ['rector' => 'ver', 'coord_academico' => self::CONFIGURABLE, 'coord_convivencia' => self::CONFIGURABLE, 'coord_combinado' => self::CONFIGURABLE, 'secretaria' => self::CONFIGURABLE]],
        ];
    }

    /** Todas las claves de permiso (para crear los permisos en spatie). */
    public static function permissionKeys(): array
    {
        return array_map(static fn (array $p): string => $p['key'], self::permissions());
    }

    /** Claves de rol del tenant. */
    public static function roleKeys(): array
    {
        return array_keys(self::ROLES);
    }

    /**
     * Clasifica una celda (rol x permiso).
     *
     * @return array{type:'structural'|'configurable'|'denied', level:?string, default:bool}
     */
    public static function classifyCell(?string $cell): array
    {
        if ($cell === null) {
            return ['type' => 'denied', 'level' => null, 'default' => false];
        }
        if ($cell === self::CONFIGURABLE || $cell === self::CONFIGURABLE_ON) {
            return ['type' => 'configurable', 'level' => null, 'default' => $cell === self::CONFIGURABLE_ON];
        }

        return ['type' => 'structural', 'level' => $cell, 'default' => true];
    }

    /**
     * Permisos que se OTORGAN por defecto a un rol al sembrar: todos los
     * estructurales + los configurables con default ON.
     *
     * @return list<string>
     */
    public static function defaultGrantsFor(string $roleKey): array
    {
        $grants = [];
        foreach (self::permissions() as $permission) {
            $info = self::classifyCell($permission['cells'][$roleKey] ?? null);
            if ($info['type'] === 'structural' || ($info['type'] === 'configurable' && $info['default'])) {
                $grants[] = $permission['key'];
            }
        }

        return $grants;
    }

    /** Devuelve la clasificacion de una celda concreta por claves. */
    public static function cellFor(string $roleKey, string $permKey): array
    {
        foreach (self::permissions() as $permission) {
            if ($permission['key'] === $permKey) {
                return self::classifyCell($permission['cells'][$roleKey] ?? null);
            }
        }

        return ['type' => 'denied', 'level' => null, 'default' => false];
    }

    /** ¿La celda (rol x permiso) es configurable por el colegio? */
    public static function isConfigurable(string $roleKey, string $permKey): bool
    {
        return self::cellFor($roleKey, $permKey)['type'] === 'configurable';
    }
}
