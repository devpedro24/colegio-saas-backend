<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_contact_settings', fn (Blueprint $table) => $table->string('demo_email', 254)->nullable());
    }

    public function down(): void
    {
        Schema::table('platform_contact_settings', fn (Blueprint $table) => $table->dropColumn('demo_email'));
    }
};
