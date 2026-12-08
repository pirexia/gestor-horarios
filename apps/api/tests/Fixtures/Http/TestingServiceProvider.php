<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Support\Audit\AuditActorResolver;
use App\Support\Organization\RequestOrganizationResolver;
use Illuminate\Support\ServiceProvider;

/**
 * Proveedor de las piezas de prueba HTTP del aislamiento (DEC-24, REQ-CORE-050): el resolutor que toma la organización
 * de un estado del servidor y las rutas `api/_testing/*`. Lo registran SOLO `Tests\TestCase` y el router del E2E real
 * (`tests/Fixtures/E2E/server.php`, DEC-30); nada de `app/` lo conoce, así que no existe en ningún otro entorno ni en
 * una imagen de producción (que no lleva `tests/`, DEC-43).
 */
final class TestingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TestingOrganizationState::class);
        $this->app->bind(RequestOrganizationResolver::class, TestingRequestOrganizationResolver::class);
        // Actor de la auditoría en las rutas de prueba (spec 0.9 §1.1; ADR-004 §6).
        $this->app->singleton(TestingAuditActorState::class);
        $this->app->bind(AuditActorResolver::class, TestingAuditActorResolver::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/routes.php');
    }
}
