<?php

declare(strict_types=1);

namespace App\Support\Organization\Cache;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * Lista blanca de drivers de caché (DEC-26, ADR-002 §8): solo `redis` y `database` aíslan por organización con el
 * prefijo dinámico. `array`, `file`, `memcached`, `failover`… no lo hacen (o no de forma verificada) y compartirían
 * datos entre organizaciones. Se comprueba el driver de `cache.default` y el del limitador de tasa (`cache.limiter`,
 * o el por defecto si no se fija). Solo con `APP_ENV=testing` se admite además `array` (la suite lo fuerza).
 */
final class OrganizationCacheGuard
{
    public static function assert(Repository $config, string $environment): void
    {
        $allowed = OrganizationCacheDrivers::ALLOWED;
        if ($environment === 'testing') {
            $allowed[] = 'array';
        }

        $default = (string) $config->get('cache.default');
        $limiter = $config->get('cache.limiter');

        foreach (array_filter(['cache.default' => $default, 'cache.limiter' => is_string($limiter) ? $limiter : null]) as $key => $store) {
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
