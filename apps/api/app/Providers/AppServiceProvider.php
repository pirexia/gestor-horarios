<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Audit\AuditSupport;
use App\Support\Console\PurgeOrganizationQueue;
use App\Support\Console\SyncRoleTemplates;
use App\Support\Database\PlatformConnectionGuard;
use App\Support\Http\RequestTransaction;
use App\Support\I18n\MissingKeyHandler;
use App\Support\Modules\Http\DenyingModuleEnabled;
use App\Support\Modules\Http\DenyingPermission;
use App\Support\Modules\ModuleRegistry;
use App\Support\Organization\ActiveOrganizations;
use App\Support\Organization\Cache\OrganizationCacheDrivers;
use App\Support\Organization\Cache\OrganizationCacheGuard;
use App\Support\Organization\DatabaseActiveOrganizations;
use App\Support\Organization\DatabaseOrganizationResolver;
use App\Support\Organization\DenyingRequestOrganizationResolver;
use App\Support\Organization\OrganizationContext;
use App\Support\Organization\OrganizationResolver;
use App\Support\Organization\RequestOrganizationResolver;
use App\Support\Queue\OrganizationQueue;
use App\Support\Queue\OrganizationQueueGuard;
use Illuminate\Cache\CacheManager;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Conexión de plataforma (BYPASSRLS) prohibida durante una petición HTTP (ADR-002 §2, REQ-CORE-032).
        PlatformConnectionGuard::register($this->app);

        // Contexto de organización (ADR-002 §6.1): un único servicio por proceso, sin organización al arrancar.
        $this->app->singleton(OrganizationContext::class);

        // Traducción de public_id a ID interno, solo en consola y con el cuarto rol (D-50, DEC-52): si la conexión no es la
        // prevista, deniega con un error tipado (la suite registra la sonda, DEC-23).
        $this->app->bind(OrganizationResolver::class, DatabaseOrganizationResolver::class);

        // Enumeración de las organizaciones `activa` para el planificador (DEC-34, DEC-76; la suite registra la sonda).
        $this->app->bind(ActiveOrganizations::class, DatabaseActiveOrganizations::class);

        // Almacenes `redis` y `database` con prefijo por operación (ADR-002 §8, DEC-26).
        $this->app->afterResolving('cache', static function (CacheManager $manager): void {
            OrganizationCacheDrivers::register($manager);
        });

        // Resolutor HTTP (DEC-06, DEC-24): hasta el 1.2 no identifica a nadie. El de prueba toma la organización de un
        // estado del servidor, nunca de la petición, y lo registra solo la suite de tests, de modo que
        // nada de `app/` lo conoce ni existe en ningún entorno de la aplicación (REQ-CORE-050, 052).
        $this->app->bind(RequestOrganizationResolver::class, DenyingRequestOrganizationResolver::class);

        // Auditoría transversal (ADR-004): registro, actor y correlación, reloj.
        AuditSupport::register($this->app);

        // La transacción por petición se revierte si la petición falla (issue #96).
        RequestTransaction::register($this->app);

        // Registro en memoria de los módulos (spec 0.10, DEC-130): cada proveedor de módulo registra su descriptor.
        $this->app->singleton(ModuleRegistry::class);

        // Colas por organización (ADR-002 §7): manejador de la cola con contrato y runFor(), proveedor de fallos saneado.
        OrganizationQueue::register($this->app);
    }

    public function boot(): void
    {
        // Alias PROVISIONALES de middleware de módulo (spec 0.10, DEC-131): deniegan siempre (403, sin dato). Los sustituyen
        // `module-enabled` en el paso 1.1 y `permission` en el 1.5.
        $router = $this->app->make('router');
        $router->aliasMiddleware('permission', DenyingPermission::class);
        $router->aliasMiddleware('module-enabled', DenyingModuleEnabled::class);

        // Con todos los proveedores ya registrados: dependencias, ciclos y esenciales (REQ-CORE-902); falla el arranque.
        $this->app->make(ModuleRegistry::class)->assertCoherent();

        // `php artisan optimize` (despliegue) guarda en caché la lista de módulos.
        $this->optimizes(optimize: 'modules:cache', clear: 'modules:clear');

        // Solo `redis` y `database` aíslan la caché por organización (DEC-26); falla en cerrado al arrancar.
        OrganizationCacheGuard::assert($this->app['config'], $this->app->environment());

        // El registro de fallos y la conexión de las colas, en cerrado (sec B1, db H6).
        OrganizationQueueGuard::assert($this->app['config']);

        // Comandos de plataforma. Purga de las colas de una organización: DEC-37.
        // Sincronización de plantillas de rol, tras las migraciones que las cambien: DEC-84 y DEC-87.
        $this->commands([PurgeOrganizationQueue::class, SyncRoleTemplates::class]);

        // Estampado de organization_id en el payload y ganchos del worker (ADR-002 §7.1 y §7.3).
        OrganizationQueue::boot($this->app);

        // Morph map estricto y ejecución de los comandos de consola (ADR-004 §1 y §6).
        AuditSupport::boot($this->app);

        // Clave de idioma ausente: excepción en local y testing; registro y respaldo es-ES en producción (DEC-105).
        MissingKeyHandler::register($this->app);

        // Sin contexto la caché usa el prefijo `platform:` desde el arranque (ADR-002 §8).
        $this->app->make(OrganizationContext::class);
    }
}
