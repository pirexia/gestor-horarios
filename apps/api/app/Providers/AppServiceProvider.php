<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Database\PlatformConnectionGuard;
use App\Support\Organization\DenyingRequestOrganizationResolver;
use App\Support\Organization\OrganizationContext;
use App\Support\Organization\RequestOrganizationResolver;
use Illuminate\Support\ServiceProvider;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Http\TestingRequestOrganizationResolver;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Conexión de plataforma (BYPASSRLS) prohibida durante una petición HTTP (ADR-002 §2, REQ-CORE-032).
        PlatformConnectionGuard::register($this->app);

        // Contexto de organización (ADR-002 §6.1): un único servicio por proceso, sin organización al arrancar.
        $this->app->singleton(OrganizationContext::class);

        // Resolutor HTTP (DEC-06, DEC-24): hasta el 1.2 no identifica a nadie. El de prueba toma la organización de un
        // estado del servidor, nunca de la petición, y SOLO existe con APP_ENV=testing (REQ-CORE-050, 052).
        $this->app->bind(RequestOrganizationResolver::class, DenyingRequestOrganizationResolver::class);

        if ($this->app->environment('testing')) {
            $this->app->singleton(TestingOrganizationState::class);
            $this->app->bind(RequestOrganizationResolver::class, TestingRequestOrganizationResolver::class);
        }
    }

    public function boot(): void
    {
        // `php artisan optimize` (despliegue) guarda en caché la lista de módulos.
        $this->optimizes(optimize: 'modules:cache', clear: 'modules:clear');

        // Fija el prefijo de caché `platform:` desde el arranque (sin contexto, ADR-002 §8).
        $this->app->make(OrganizationContext::class);

        // Rutas de prueba del aislamiento: solo en `testing` (REQ-CORE-050, DEC-17).
        if ($this->app->environment('testing')) {
            $this->loadRoutesFrom(base_path('routes/testing.php'));
        }
    }
}
