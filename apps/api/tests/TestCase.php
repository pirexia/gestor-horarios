<?php

namespace Tests;

use App\Support\Audit\AuditRegistry;
use App\Support\Organization\ActiveOrganizations;
use App\Support\Organization\OrganizationContext;
use App\Support\Organization\OrganizationResolver;
use App\Support\Queue\OrganizationDispatcher;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Fixtures\Http\TestingServiceProvider;
use Tests\Fixtures\Modules\Auditoria\Infrastructure\AuditoriaAudit;
use Tests\Fixtures\Organization\ProbeActiveOrganizations;
use Tests\Fixtures\Organization\ProbeOrganizationResolver;
use Tests\Fixtures\Queue\ProbeOrganizationJob;
use Tests\Fixtures\Queue\ProbePlatformJob;
use Tests\Support\FixtureModules;
use Tests\Support\ProbeData;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    /** Nombre de la tarea programada de sonda por organización (REQ-CORE-019). */
    public const PROBE_SCHEDULED_TASK = 'probe.per-organization';

    /**
     * Los módulos de *fixture* (el dorado `ZFIX`, spec 0.10 DEC-148 c) se registran al crear la aplicación, ANTES de que
     * `RefreshDatabase` migre: así su migración, su idioma y su auditoría ya están cargados. Solo la suite los registra.
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        FixtureModules::register($app);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Raíz de organizaciones de sonda (DEC-23): tabla compartida solo en tests, y su resolutor de public_id.
        config()->set('organizations.shared_tables.probe_organizations', 'fixture');
        $this->app->bind(OrganizationResolver::class, ProbeOrganizationResolver::class);

        // Enumerador de organizaciones de sonda (DEC-34) y su tarea programada por organización (DEC-36, REQ-CORE-019):
        // el TestCase la registra al resolverse el planificador; nada de `app/` ni de `routes/` la conoce.
        $this->app->bind(ActiveOrganizations::class, ProbeActiveOrganizations::class);
        $registerProbeTask = static function (Schedule $schedule): void {
            $schedule->call(static fn () => app(OrganizationDispatcher::class)->dispatchForEach(static fn () => new ProbeOrganizationJob('record')))
                ->name(self::PROBE_SCHEDULED_TASK)
                ->daily();
        };
        $this->app->afterResolving(Schedule::class, $registerProbeTask);
        if ($this->app->resolved(Schedule::class)) {
            $registerProbeTask($this->app->make(Schedule::class));   // ya resuelto durante el arranque de la aplicación
        }

        // Lista cerrada de jobs de plataforma (DEC-35): vacía en `app/`; la suite añade solo el job de sonda.
        config()->set('organizations.platform_jobs', [ProbePlatformJob::class]);

        // Resolutor HTTP de prueba y rutas `api/_testing/*` (DEC-24): solo los registra la suite, nunca `app/`.
        $this->app->register(TestingServiceProvider::class);

        // Modelos de *fixture* auditables del 0.9: su alias, eventos y cobertura, como los registrará cada módulo.
        AuditoriaAudit::register($this->app->make(AuditRegistry::class));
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
