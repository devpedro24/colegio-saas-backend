<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('departamento', 2)->nullable();
            $table->string('municipio', 5)->nullable();
            $table->string('referencia_publica', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', fn (Blueprint $table) => $table->dropColumn(['departamento', 'municipio', 'referencia_publica']));
    }
};
