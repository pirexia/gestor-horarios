<?php

declare(strict_types=1);

namespace App\Support\Organization\Cache;

use App\Support\Organization\OrganizationContext;
use Illuminate\Cache\DatabaseStore;

/** Igual que {@see OrganizationRedisStore}, para el almacén `database` (ADR-002 §8, DEC-26). */
final class OrganizationDatabaseStore extends DatabaseStore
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
