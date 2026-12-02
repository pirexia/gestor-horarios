<?php

declare(strict_types=1);

namespace App\Support\Organization\Cache;

use App\Support\Organization\OrganizationContext;
use Illuminate\Cache\RedisStore;

/**
 * Almacén Redis cuyo prefijo se resuelve POR OPERACIÓN desde {@see OrganizationContext::cachePrefix()} (ADR-002 §8,
 * enmienda DEC-26). Un `Cache\Repository` retenido por un servicio (limitador de tasa, inyección en constructor) sigue
 * al contexto vigente en cada lectura, escritura y bloqueo, sin depender de descartar drivers al cambiar de organización.
 *
 * Se logra con un gancho de propiedad (PHP 8.4) sobre el `$prefix` del almacén de Laravel: toda la lógica del
 * almacén (pipelines, etiquetas, bloqueos) lo lee y no hay que replicar ningún método.
 */
final class OrganizationRedisStore extends RedisStore
{
    /** @var string */
    protected $prefix {
        // @phpstan-ignore propertyGetHook.noRead (virtual: lo dicta el contexto, el valor heredado no se lee)
        get => app(OrganizationContext::class)->cachePrefix();
        set { // @phpstan-ignore propertySetHook.noAssign
            // El prefijo lo dicta el contexto en cada operación; el que fija el constructor del almacén se ignora.
        }
    }
}
