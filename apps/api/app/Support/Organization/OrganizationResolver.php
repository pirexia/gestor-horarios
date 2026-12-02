<?php

declare(strict_types=1);

namespace App\Support\Organization;

/**
 * Traduce el identificador público de una organización (ULID, DEC-21) a su ID interno (DEC-23).
 *
 * El núcleo solo conoce esta interfaz. En el paso 0.7 la implementa una tabla de sonda de los tests; el 0.8 la
 * sustituirá por la tabla real `organizations` sin tocar los comandos. Devuelve `null` si no existe.
 */
interface OrganizationResolver
{
    public function resolve(string $publicId): ?int;
}
