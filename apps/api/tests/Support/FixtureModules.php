<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Support\Modules\ModuleRegistry;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Tests\Fixtures\Modules\Zfix\Infrastructure\ZfixServiceProvider;

/**
 * Módulos de *fixture* que se cargan SOLO en `testing` (spec 0.10, DEC-148 c): `ModuleLoader::providers()` mira únicamente
 * `app/Modules`, así que ni el dorado `ZFIX` ni nada de `tests/` existe en ningún otro entorno ni en la imagen de producción.
 * Lo llaman `Tests\TestCase` y, en la entrega 3, las APIs del E2E real (el mismo mecanismo que `TestingServiceProvider`).
 */
final class FixtureModules
{
    /** @var list<class-string<ServiceProvider>> */
    public const PROVIDERS = [ZfixServiceProvider::class];

    /** Registra los proveedores (con su idioma, su migración y su auditoría) y vuelve a comprobar la coherencia del registro. */
    public static function register(Application $app): void
    {
        foreach (self::PROVIDERS as $provider) {
            $app->register($provider);
        }

        $app->make(ModuleRegistry::class)->assertCoherent();
    }
}
