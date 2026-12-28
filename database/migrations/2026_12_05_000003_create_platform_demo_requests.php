<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_demo_requests', function (Blueprint $table) {
            $table->char('url_token', 24)->primary();
            $table->string('nombre', 120);
            $table->string('correo', 254);
            $table->string('celular', 32);
            $table->string('colegio', 180);
            $table->string('cargo', 80);
            $table->unsignedInteger('estudiantes');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['created_at', 'url_token']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_demo_requests');
    }
};
