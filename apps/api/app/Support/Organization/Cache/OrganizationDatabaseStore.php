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
        get => app(OrganizationContext::class)->cachePrefix();
        set => null;
    }
}
