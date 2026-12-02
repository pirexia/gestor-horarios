<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use App\Support\Organization\RequestOrganizationResolver;
use Illuminate\Support\ServiceProvider;

/**
 * Proveedor de las piezas de prueba HTTP del aislamiento (DEC-24, REQ-CORE-050): el resolutor que toma la organización
 * de un estado del servidor y las rutas `api/_testing/*`. Lo registra SOLO `Tests\TestCase`; nada de `app/` lo conoce,
 * así que no existe en ningún otro entorno ni en una imagen de producción (que no lleva `Tests\`).
 */
final class TestingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TestingOrganizationState::class);
        $this->app->bind(RequestOrganizationResolver::class, TestingRequestOrganizationResolver::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(base_path('routes/testing.php'));
    }
}
