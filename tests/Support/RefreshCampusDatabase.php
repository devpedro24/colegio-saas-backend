<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabase;

trait RefreshCampusDatabase
{
    use RefreshDatabase { refreshDatabase as private refreshWithTransaction; }

    public function refreshDatabase(): void
    {
        if (config('database.default') !== 'pgsql') {
            $this->refreshWithTransaction();

            return;
        }

        // Provisioning a school creates a database, which PostgreSQL forbids in a transaction.
        $database = config('database.connections.pgsql.database');
        if (! preg_match('/^codex_sedes_test_[a-f0-9]{12}$/D', $database)) {
            throw new \RuntimeException('Use the disposable database from scripts/test-sedes-postgres.php.');
        }
        $this->artisan('migrate:fresh', ['--database' => 'pgsql', '--force' => true])->assertExitCode(0);
        \Stancl\Tenancy\DatabaseConfig::generateDatabaseNamesUsing(
            fn ($tenant) => $database.'_t_'.substr(hash('sha256', $tenant->id), 0, 10)
        );
    }
}
