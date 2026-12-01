<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE user_notification_updates DROP CONSTRAINT notification_updates_source');
        Schema::table('user_notification_updates', function (Blueprint $table) {
            $table->foreignId('resultado_traslado_id')->nullable()->constrained('matricula_resultados_traslado')->cascadeOnDelete();
            $table->unique(['user_id', 'resultado_traslado_id'], 'internal_equivalence_updates_once');
        });
        DB::statement('ALTER TABLE user_notification_updates ADD CONSTRAINT notification_updates_source CHECK (
            num_nonnulls(recurso_id, asistencia_marca_id, evento_id, resultado_traslado_id) = 1
            AND (asistencia_solicitud_id IS NULL OR asistencia_marca_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::table('user_notification_updates')->whereNotNull('resultado_traslado_id')->delete();
        DB::statement('ALTER TABLE user_notification_updates DROP CONSTRAINT notification_updates_source');
        Schema::table('user_notification_updates', function (Blueprint $table) {
            $table->dropUnique('internal_equivalence_updates_once');
            $table->dropConstrainedForeignId('resultado_traslado_id');
        });
        DB::statement('ALTER TABLE user_notification_updates ADD CONSTRAINT notification_updates_source CHECK (
            num_nonnulls(recurso_id, asistencia_marca_id, evento_id) = 1
            AND (asistencia_solicitud_id IS NULL OR asistencia_marca_id IS NOT NULL))');
    }
};
