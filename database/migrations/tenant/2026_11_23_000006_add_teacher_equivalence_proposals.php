<?php

declare(strict_types=1);

use App\Rbac\PermissionMatrix;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const KEYS = ['academico.matriculas.proponer_equivalencias'];

    public function up(): void
    {
        Schema::table('matricula_definitivas_externas', fn (Blueprint $table) => $table->jsonb('propuestas')->nullable());
        foreach (PermissionMatrix::permissions() as $entry) {
            if (! in_array($entry['key'], self::KEYS, true)) {
                continue;
            }
            $permission = Permission::findOrCreate($entry['key'], 'web');
            foreach ($entry['cells'] as $roleKey => $cell) {
                $policy = PermissionMatrix::classifyCell($cell);
                if (! $policy['default']) {
                    continue;
                }
                $role = Role::where('name', $roleKey)->where('guard_name', 'web')->first();
                $role?->givePermissionTo($permission);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('matricula_definitivas_externas', fn (Blueprint $table) => $table->dropColumn('propuestas'));
        Permission::whereIn('name', self::KEYS)->where('guard_name', 'web')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
