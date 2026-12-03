<?php

namespace Tests;

use App\Support\Organization\OrganizationContext;
use App\Support\Organization\OrganizationResolver;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Fixtures\Http\TestingServiceProvider;
use Tests\Fixtures\Organization\ProbeOrganizationResolver;
use Tests\Fixtures\Queue\ProbePlatformJob;
use Tests\Support\ProbeData;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Raíz de organizaciones de sonda (DEC-23): tabla compartida solo en tests, y su resolutor de public_id.
        config()->set('organizations.shared_tables.probe_organizations', 'fixture');
        $this->app->bind(OrganizationResolver::class, ProbeOrganizationResolver::class);

        // Lista cerrada de jobs de plataforma (DEC-35): vacía en `app/`; la suite añade solo el job de sonda.
        config()->set('organizations.platform_jobs', [ProbePlatformJob::class]);

        // Resolutor HTTP de prueba y rutas `api/_testing/*` (DEC-24): solo los registra la suite, nunca `app/`.
        $this->app->register(TestingServiceProvider::class);
    }

    /**
     * REQ-CORE-053: un test que deja contexto de organización residual (en la aplicación o en la transacción de la
     * conexión) falla. Se comprueba ANTES de que RefreshDatabase revierta, para que la reversión no lo enmascare.
     */
    protected function tearDown(): void
    {
        try {
            $this->assertOrganizationContextClean();
        } finally {
            parent::tearDown();
        }
    }

    protected function assertOrganizationContextClean(): void
    {
        if (! isset($this->app)) {
            return;
        }

        // `ProbeData::context()` es el atajo crudo de los tests de RLS: no es contexto del servicio.
        ProbeData::clearRawContext();

        $residual = [];

        if ($this->app->make(OrganizationContext::class)->hasContext()) {
            $residual[] = 'el servicio OrganizationContext sigue con organización';
        }

        try {
            $connection = DB::connection();
            if ($connection->transactionLevel() > 0) {
                $value = $connection->selectOne("select current_setting('app.organization_id', true) as value")->value ?? '';
                if ($value !== '') {
                    $residual[] = 'la transacción conserva app.organization_id';
                }
            }
        } catch (Throwable) {
            // Conexión inutilizable: nada que comprobar.
        }

        if ($residual !== []) {
            throw new RuntimeException('Contexto de organización residual al terminar el test (REQ-CORE-053): '.implode('; ', $residual).'.');
        }
    }
}
