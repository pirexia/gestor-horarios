<?php

declare(strict_types=1);

namespace App\Support\Organization\Cache;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * Lista blanca de drivers de caché (DEC-26, ADR-002 §8): solo `redis` y `database` aíslan por organización con el
 * prefijo dinámico. `array`, `file`, `memcached`, `failover`… no lo hacen (o no de forma verificada) y compartirían
 * datos entre organizaciones. Se comprueban TODOS los almacenes que la configuración referencia: `cache.default`, el del
 * limitador de tasa (`cache.limiter`, o el por defecto si no se fija) y el de las sesiones respaldadas por caché
 * (`session.store`). Un almacén referenciado que no exista o no esté admitido impide arrancar (fallo en cerrado).
 * Los almacenes no admitidos NO se eliminan de `config/cache.php`: Laravel 13 vuelve a fusionar los suyos por defecto
 * (file, memcached, failover, dynamodb, octane, storage, session), así que quitarlos no sirve; lo que impide su uso es esta
 * guarda y la prohibición de `Cache::store()`/`Cache::driver()` fuera de `app/Support` (T-17). Solo con `APP_ENV=testing`
 * se admite además `array` (la suite lo fuerza).
 */
final class OrganizationCacheGuard
{
    public static function assert(Repository $config, string $environment): void
    {
        $allowed = OrganizationCacheDrivers::ALLOWED;
        if ($environment === 'testing') {
            $allowed[] = 'array';
        }

        $references = [];
        foreach (['cache.default', 'cache.limiter', 'session.store'] as $key) {
            $store = $config->get($key);
            if (is_string($store) && $store !== '') {
                $references[$key] = $store;
            }
        }

        foreach ($references as $key => $store) {
            $driver = $config->get("cache.stores.{$store}.driver");
            if (! is_string($driver) || ! in_array($driver, $allowed, true)) {
                throw new RuntimeException(sprintf(
                    'El almacén de caché «%s» de %s no está admitido (driver «%s»): solo %s aíslan por organización.',
                    $store,
                    $key,
                    is_string($driver) ? $driver : 'desconocido',
                    implode(' y ', OrganizationCacheDrivers::ALLOWED),
                ));
            }
        }
    }
}
