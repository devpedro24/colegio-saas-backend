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
            $table->foreignId('valoracion_ingreso_id')->nullable()->constrained('matricula_valoraciones_ingreso')->cascadeOnDelete();
            $table->unique(['user_id', 'valoracion_ingreso_id'], 'assessment_updates_once');
        });
        DB::statement('ALTER TABLE user_notification_updates DROP CONSTRAINT notification_updates_source');
        DB::statement('ALTER TABLE user_notification_updates ADD CONSTRAINT notification_updates_source CHECK (
            num_nonnulls(recurso_id, asistencia_marca_id, evento_id, resultado_traslado_id, valoracion_ingreso_id) = 1
            AND (asistencia_solicitud_id IS NULL OR asistencia_marca_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::table('user_notification_updates')->whereNotNull('valoracion_ingreso_id')->delete();
        DB::statement('ALTER TABLE user_notification_updates DROP CONSTRAINT notification_updates_source');
        Schema::table('user_notification_updates', function (Blueprint $table) {
            $table->dropUnique('assessment_updates_once');
            $table->dropConstrainedForeignId('valoracion_ingreso_id');
        });
        DB::statement('ALTER TABLE user_notification_updates ADD CONSTRAINT notification_updates_source CHECK (
            num_nonnulls(recurso_id, asistencia_marca_id, evento_id, resultado_traslado_id) = 1
            AND (asistencia_solicitud_id IS NULL OR asistencia_marca_id IS NOT NULL))');
    }
};
