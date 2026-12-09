<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recuperaciones_academicas', function (Blueprint $table) {
            $table->string('fuente_origen', 64)->nullable();
            $table->jsonb('rectificacion')->nullable();
            $table->dropUnique('recuperacion_unica_por_ambito');
        });
        DB::statement("CREATE UNIQUE INDEX recuperacion_vigente_por_ambito ON recuperaciones_academicas
            (matricula_id, asignacion_id, alcance) WHERE estado <> 'sustituida'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX recuperacion_vigente_por_ambito');
        Schema::table('recuperaciones_academicas', function (Blueprint $table) {
            $table->unique(['matricula_id', 'asignacion_id', 'alcance'], 'recuperacion_unica_por_ambito');
            $table->dropColumn(['fuente_origen', 'rectificacion']);
        });
    }
};
