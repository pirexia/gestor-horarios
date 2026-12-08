<?php

declare(strict_types=1);

namespace App\Support\Organization;

use RuntimeException;
use Throwable;

/** La conexión del resolutor no abre o no es la prevista (`horarios_resolver` con BYPASSRLS): falla en cerrado, nunca «no existe» en silencio. */
final class OrganizationResolverUnavailable extends RuntimeException
{
    public static function make(?Throwable $previous = null): self
    {
        return new self(__('organizations.console.resolver_unavailable'), previous: $previous);
    }
}
