<?php

declare(strict_types=1);

namespace App\Support\Organization;

use RuntimeException;

/**
 * Se pidió la organización en curso (o se usó un modelo de organización) sin que haya ninguna (ADR-002 D3,
 * REQ-CORE-001). Falla en cerrado: nunca devuelve `null` ni una consulta sin filtrar.
 */
final class OrganizationContextMissing extends RuntimeException
{
    public static function make(): self
    {
        return new self('No hay organización en curso: los datos de organización solo se tocan dentro de OrganizationContext::runFor().');
    }
}
