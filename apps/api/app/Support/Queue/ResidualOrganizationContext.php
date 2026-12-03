<?php

declare(strict_types=1);

namespace App\Support\Queue;

use RuntimeException;

/** El worker iba a tomar un trabajo con contexto o transacción residuales (ADR-002 §7.3, REQ-CORE-038). */
final class ResidualOrganizationContext extends RuntimeException
{
    public static function make(): self
    {
        return new self('Contexto de organización o transacción residual antes de tomar el siguiente trabajo: el worker se detiene (REQ-CORE-038).');
    }
}
