<?php

declare(strict_types=1);

namespace App\Support\Organization;

/**
 * Traduce el identificador público de una organización (ULID, DEC-21) a su ID interno (DEC-23).
 *
 * El núcleo solo conoce esta interfaz. La aplicación usa {@see DatabaseOrganizationResolver} sobre `organizations`; los
 * tests de mecanismo, una tabla de sonda. Devuelve `null` si no existe.
 */
interface OrganizationResolver
{
    public function resolve(string $publicId): ?int;
}
