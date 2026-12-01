<?php

use App\Services\Ingreso\FinalGradeCertificates;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(FinalGradeCertificates::TABLE, function (Blueprint $t) {
            $t->bigIncrements('consecutivo');
            $t->char('token', 24)->unique();
            $t->foreignId('matricula_id')->constrained('matriculas')->restrictOnDelete();
            $t->unsignedInteger('version_decision');
            $t->unique(['matricula_id', 'version_decision'], 'certificado_por_decision');
            $t->char('huella_decision', 64);
            $t->jsonb('definitivas');
            $t->string('ambito');
            $t->string('colegio');
            $t->string('estudiante');
            $t->string('ano');
            $t->string('grado');
            $t->string('grupo');
            $t->foreignId('firmante_id')->constrained('users')->restrictOnDelete();
            $t->string('firmante');
            $t->date('fecha_expedicion');
            $t->char('codigo_verificacion_hash', 64)->unique();
            $t->string('pdf_path')->nullable();
            $t->char('pdf_sha256', 64)->nullable();
        });
        $permission = Permission::findOrCreate(FinalGradeCertificates::ISSUE, 'web');
        Role::where('name', 'rector')->where('guard_name', 'web')->first()?->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (DB::table(FinalGradeCertificates::TABLE)->exists()) {
            throw new RuntimeException('La tabla contiene certificados finales emitidos.');
        }
        Schema::dropIfExists(FinalGradeCertificates::TABLE);
        Permission::where('name', FinalGradeCertificates::ISSUE)->where('guard_name', 'web')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
