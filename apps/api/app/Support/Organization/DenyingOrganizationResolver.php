<?php

declare(strict_types=1);

namespace App\Support\Organization;

/**
 * Resolutor por defecto de la aplicación hasta el 0.8: no resuelve nada y lo dice con un error tipado, en vez del error
 * de contenedor por binding ausente. La suite lo sustituye por la sonda (DEC-23).
 */
final class DenyingOrganizationResolver implements OrganizationResolver
{
    public function resolve(string $publicId): ?int
    {
        throw OrganizationResolverUnavailable::make();
    }
}
