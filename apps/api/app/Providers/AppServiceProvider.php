<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Database\PlatformConnectionGuard;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Conexión de plataforma (BYPASSRLS) prohibida durante una petición HTTP (ADR-002 §2, REQ-CORE-032).
        PlatformConnectionGuard::register($this->app);
    }

    public function boot(): void
    {
        // `php artisan optimize` (despliegue) guarda en caché la lista de módulos.
        $this->optimizes(optimize: 'modules:cache', clear: 'modules:clear');
    }
}
