<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_outgoing_mail', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('host');
            $table->unsignedSmallInteger('port');
            $table->string('email', 254);
            $table->string('sender_name', 120);
            $table->string('username', 254);
            $table->text('app_password');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_outgoing_mail');
    }
};
