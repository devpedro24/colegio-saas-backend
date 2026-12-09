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
            $table->foreignId('definitiva_externa_id')->nullable()->constrained('matricula_definitivas_externas')->cascadeOnDelete();
            $table->unique(['user_id', 'definitiva_externa_id', 'deduplication_key'], 'certified_grade_updates_once');
        });
        DB::statement('ALTER TABLE user_notification_updates DROP CONSTRAINT notification_updates_source');
        DB::statement('ALTER TABLE user_notification_updates ADD CONSTRAINT notification_updates_source CHECK (
            num_nonnulls(recurso_id, asistencia_marca_id, evento_id, resultado_traslado_id, valoracion_ingreso_id, definitiva_externa_id) = 1
            AND (asistencia_solicitud_id IS NULL OR asistencia_marca_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::table('user_notification_updates')->whereNotNull('definitiva_externa_id')->delete();
        DB::statement('ALTER TABLE user_notification_updates DROP CONSTRAINT notification_updates_source');
        Schema::table('user_notification_updates', function (Blueprint $table) {
            $table->dropUnique('certified_grade_updates_once');
            $table->dropConstrainedForeignId('definitiva_externa_id');
        });
        DB::statement('ALTER TABLE user_notification_updates ADD CONSTRAINT notification_updates_source CHECK (
            num_nonnulls(recurso_id, asistencia_marca_id, evento_id, resultado_traslado_id, valoracion_ingreso_id) = 1
            AND (asistencia_solicitud_id IS NULL OR asistencia_marca_id IS NOT NULL))');
    }
};
