<?php

declare(strict_types=1);

namespace App\Support\Organization;

use RuntimeException;

/** No hay resolutor real de `public_id` de organización (la tabla llega en el 0.8): falla en cerrado y con mensaje claro. */
final class OrganizationResolverUnavailable extends RuntimeException
{
    public static function make(): self
    {
        return new self(__('organizations.console.resolver_unavailable'));
    }
}
