<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Demo\Infrastructure;

use Illuminate\Support\ServiceProvider;

/** Módulo de prueba: demuestra el autodescubrimiento sin depender de un módulo real. */
final class DemoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('fixtures.demo.registered', true);
    }
}
