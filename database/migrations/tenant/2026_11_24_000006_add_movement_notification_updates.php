<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_notification_updates', function (Blueprint $table) {
            $table->foreignId('movimiento_id')->nullable()->constrained('matricula_movimientos')->cascadeOnDelete();
            $table->unique('movimiento_id', 'enrollment_movement_notice_once');
        });
        $this->sourceConstraint(true);
    }

    public function down(): void
    {
        DB::table('user_notification_updates')->whereNotNull('movimiento_id')->delete();
        $this->sourceConstraint(false);
        Schema::table('user_notification_updates', function (Blueprint $table) {
            $table->dropUnique('enrollment_movement_notice_once');
            $table->dropConstrainedForeignId('movimiento_id');
        });
    }

    private function sourceConstraint(bool $withMovement): void
    {
        $columns = 'recurso_id, asistencia_marca_id, evento_id, resultado_traslado_id, valoracion_ingreso_id, definitiva_externa_id';
        if ($withMovement) {
            $columns .= ', movimiento_id';
        }
        DB::statement('ALTER TABLE user_notification_updates DROP CONSTRAINT notification_updates_source');
        DB::statement("ALTER TABLE user_notification_updates ADD CONSTRAINT notification_updates_source CHECK (
            num_nonnulls($columns) = 1 AND (asistencia_solicitud_id IS NULL OR asistencia_marca_id IS NOT NULL))");
    }
};
