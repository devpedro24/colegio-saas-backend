<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'matricula_definitivas_externas';

    private function sourceColumns(Blueprint $table, bool $nullable): void
    {
        foreach (['materia_origen', 'periodo_origen', 'valor_original'] as $field) {
            $table->string($field)->nullable($nullable)->change();
        }
        foreach (['desde', 'hasta'] as $field) {
            $table->date($field)->nullable($nullable)->change();
        }
    }

    public function up(): void
    {
        Schema::table(self::TABLE, function (Blueprint $table) {
            $this->sourceColumns($table, true);
            $table->unsignedBigInteger('origen_area_id')->nullable();
            $table->foreign('origen_area_id', 'equivalencia_area_fk')->references('id')->on(self::TABLE)->restrictOnDelete();
            $table->unique(['origen_area_id', 'materia_id'], 'equivalencia_area_materia_unica');
        });
        DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT equivalencia_origen_completo CHECK (
            ((origen_area_id IS NULL OR origen_area_id = id) AND materia_origen IS NOT NULL AND periodo_origen IS NOT NULL
                AND desde IS NOT NULL AND hasta IS NOT NULL AND valor_original IS NOT NULL)
            OR (origen_area_id IS NOT NULL AND origen_area_id <> id AND materia_origen IS NULL AND periodo_origen IS NULL
                AND desde IS NULL AND hasta IS NULL AND valor_original IS NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE '.self::TABLE.' DROP CONSTRAINT equivalencia_origen_completo');
        DB::statement('UPDATE '.self::TABLE.' AS d SET materia_origen = s.materia_origen, periodo_origen = s.periodo_origen,
            desde = s.desde, hasta = s.hasta, valor_original = s.valor_original FROM '.self::TABLE.' AS s
            WHERE d.origen_area_id = s.id AND d.id <> s.id');
        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropForeign('equivalencia_area_fk');
            $table->dropUnique('equivalencia_area_materia_unica');
            $table->dropColumn('origen_area_id');
            $this->sourceColumns($table, false);
        });
    }
};
