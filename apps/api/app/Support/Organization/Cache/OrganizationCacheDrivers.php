<?php

declare(strict_types=1);

namespace App\Support\Organization\Cache;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Foundation\Application;

/**
 * Registra los dos únicos drivers de caché admitidos con datos de organización (`redis` y `database`, DEC-26) con
 * almacenes de prefijo dinámico. Sustituye a los de Laravel con el mismo nombre de driver.
 *
 * Réplica fiel de `CacheManager::createRedisDriver()` y `createDatabaseDriver()` del framework (Laravel 13), salvo la
 * clase del almacén. Si una subida de Laravel cambia esos constructores, el test REQ-CORE-016 y el de retenidos fallan.
 */
final class OrganizationCacheDrivers
{
    /** Drivers admitidos fuera de `testing` (los demás no aíslan por organización). */
    public const ALLOWED = ['redis', 'database'];

    public static function register(CacheManager $manager): void
    {
        $manager->extend('redis', static function (Application $app, array $config) use ($manager) {
            $connection = $config['connection'] ?? 'default';
            $store = new OrganizationRedisStore(
                $app['redis'],
                '',
                $connection,
                $app['config']->get('cache.serializable_classes'),
            );

            return $manager->repository($store->setLockConnection($config['lock_connection'] ?? $connection), $config);
        });

        $manager->extend('database', static function (Application $app, array $config) use ($manager) {
            $store = new OrganizationDatabaseStore(
                $app['db']->connection($config['connection'] ?? null),
                $config['table'],
                '',
                $config['lock_table'] ?? 'cache_locks',
                $config['lock_lottery'] ?? [2, 100],
                $config['lock_timeout'] ?? 86400,
                $app['config']->get('cache.serializable_classes'),
            );

            return $manager->repository($store->setLockConnection(
                $app['db']->connection($config['lock_connection'] ?? $config['connection'] ?? null),
            ), $config);
        });
    }
}
