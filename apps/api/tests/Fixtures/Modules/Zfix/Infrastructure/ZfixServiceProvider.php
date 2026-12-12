<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Zfix\Infrastructure;

use App\Support\Audit\AuditRegistry;
use App\Support\Modules\DescribesModule;
use App\Support\Modules\ModuleDescriptor;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\FileLoader;
use Tests\Fixtures\Modules\Zfix\Domain\Models\FixtureThing;

/**
 * Proveedor del módulo ZFIX. Generado por `make:module` (stubs v1, spec 0.10): lo descubre `ModuleLoader`,
 * registra el descriptor en el registro de módulos y carga sus rutas, sus migraciones y el registro de auditoría
 * de sus entidades, si las tiene.
 */
final class ZfixServiceProvider extends ServiceProvider implements DescribesModule
{
    public function register(): void
    {
        $this->app->make(ModuleRegistry::class)->register($this->moduleDescriptor());
    }

    public function boot(): void
    {
        $loader = $this->app->make('translator')->getLoader();
        if ($loader instanceof FileLoader) {
            $loader->addPath(dirname(__DIR__, 3).'/lang');
        }

        $this->loadRoutesFrom(dirname(__DIR__).'/Http/routes.php');
        $this->loadMigrationsFrom(dirname(__DIR__).'/Database/migrations');

        $audit = $this->app->make(AuditRegistry::class);
        $audit->registerType('zfix_things', 'zfix_thing', FixtureThing::class);
        $audit->registerCoverage('zfix_things', ['modelo' => FixtureThing::class]);
    }

    public function moduleDescriptor(): ModuleDescriptor
    {
        return new ZfixDescriptor;
    }
}
