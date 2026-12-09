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
            $table->dropUnique('assessment_updates_once');
            $table->unique(['user_id', 'valoracion_ingreso_id', 'deduplication_key'], 'assessment_decision_updates_once');
        });
    }

    public function down(): void
    {
        DB::table('user_notification_updates')->whereNotNull('valoracion_ingreso_id')
            ->where('event', 'academic.assessment.rectified')->delete();
        Schema::table('user_notification_updates', function (Blueprint $table) {
            $table->dropUnique('assessment_decision_updates_once');
            $table->unique(['user_id', 'valoracion_ingreso_id'], 'assessment_updates_once');
        });
    }
};
