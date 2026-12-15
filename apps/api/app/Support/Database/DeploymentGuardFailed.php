<?php

declare(strict_types=1);

namespace App\Support\Database;

use RuntimeException;

/**
 * La guarda de entorno de despliegue (REQ-CORE-931) o la de la versión de PostgreSQL (REQ-CORE-933) ha fallado. El mensaje
 * y `$conditions` llevan solo los NOMBRES de las condiciones, nunca valores (claves, contraseñas, URL).
 */
final class DeploymentGuardFailed extends RuntimeException
{
    /** @param list<string> $conditions */
    public function __construct(public readonly array $conditions, string $guard = 'entorno de despliegue')
    {
        parent::__construct(sprintf('Guarda de %s: %s.', $guard, implode(', ', $conditions)));
    }
}
