<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * Migra con `horarios_owner` y ejecuta cada test como `horarios_app` dentro de una transacción (ADR-002 §9, D1).
 *
 * Las migraciones del producto más las tablas de sonda (`tests/Fixtures/Database/migrations`, REQ-CORE-020: solo
 * existen en tests) se aplican con la conexión `pgsql_owner`; el test usa la conexión por defecto (`pgsql`,
 * horarios_app), de modo que RLS rige también en la suite.
 */
trait RefreshesDatabaseAsOwner
{
    use RefreshDatabase {
        migrateFreshUsing as private baseMigrateFreshUsing;
    }

    /** @return array<string, mixed> */
    protected function migrateFreshUsing(): array
    {
        return ['--database' => 'pgsql_owner'] + $this->baseMigrateFreshUsing();
    }

    protected function beforeRefreshingDatabase(): void
    {
        $this->app->make('migrator')->path(base_path('tests/Fixtures/Database/migrations'));
    }

    protected function afterRefreshingDatabase(): void
    {
        DB::purge('pgsql_owner');
    }
}
