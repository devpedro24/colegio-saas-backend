<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PersistAuditLog;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Auditoria append-only (RG-002, RN-LA-001..006): la operacion auditada NUNCA
 * se rompe. El INSERT directo persiste la evidencia; si falla, el evento se
 * ENCOLA como fallback (PersistAuditLog) para reintentarlo despues.
 */
class AuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_escribe_una_entrada_en_el_log_de_plataforma(): void
    {
        AuditLogger::platform(null, 'CREATE', 'tenant', 'abc-123', null, ['status' => 'active']);

        $this->assertDatabaseHas('platform_audit_logs', [
            'accion' => 'CREATE',
            'recurso' => 'tenant',
            'recurso_id' => 'abc-123',
        ]);
    }

    public function test_filtra_el_dia_de_auditoria_en_la_zona_horaria_mostrada(): void
    {
        $admin = User::factory()->create(['role' => 'superadmin', 'status' => 'active']);
        foreach ([
            '2026-12-10 04:59:59' => 'anterior',
            '2026-12-10 05:00:00' => 'inicio',
            '2026-12-11 04:59:59' => 'fin',
            '2026-12-11 05:00:00' => 'siguiente',
        ] as $at => $event) {
            PlatformAuditLog::create(['accion' => 'UPDATE', 'recurso' => 'prueba_fechas',
                'created_at' => $at, 'valor_nuevo' => ['evento' => $event]]);
        }

        $query = http_build_query(['desde' => '2026-12-10', 'hasta' => '2026-12-10',
            'recurso' => 'prueba_fechas', 'timezone' => 'America/Bogota']);
        $result = $this->withToken($admin->createToken('platform')->plainTextToken)
            ->getJson(self::platformUrl('/api/platform/auditoria?').$query)->assertOk()->assertJsonPath('total', 2);
        $result->assertJsonPath('data.0.valor_nuevo.evento', 'fin')
            ->assertJsonPath('data.1.valor_nuevo.evento', 'inicio');
    }

    public function test_cuando_el_insert_falla_se_encola_el_fallback_para_reintentar(): void
    {
        Bus::fake();

        // Simula una caida del subsistema de auditoria: la tabla no existe.
        Schema::drop('platform_audit_logs');

        AuditLogger::platform(null, 'CREATE', 'tenant', 'abc-123');

        Bus::assertDispatched(PersistAuditLog::class);
    }
}
