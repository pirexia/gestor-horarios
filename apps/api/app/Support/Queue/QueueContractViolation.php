<?php

declare(strict_types=1);

namespace App\Support\Queue;

use RuntimeException;

/** Un trabajo no cumple el contrato de colas (ADR-002 §7.2, REQ-CORE-040). El mensaje nunca lleva datos del payload. */
final class QueueContractViolation extends RuntimeException
{
    public static function missingOrganization(): self
    {
        return new self('Trabajo de organización sin organization_id en el payload: no se ejecuta (REQ-CORE-040).');
    }

    public static function rawHandler(): self
    {
        return new self('Trabajo encolado en crudo (manejador distinto del de la cola de Laravel): no se ejecuta (REQ-CORE-040).');
    }

    public static function handlerNotReplaced(): self
    {
        return new self('El manejador de la cola de Laravel no es el que aplica el contrato de organización: no se ejecuta (REQ-CORE-040).');
    }

    public static function commandMismatch(): self
    {
        return new self('La clase del comando serializado no coincide con commandName del payload: no se ejecuta (REQ-CORE-040).');
    }

    public static function unscopedDispatch(): self
    {
        return new self('Un trabajo único o de lote de organización no puede encolarse sin contexto de organización: su bloqueo o su lote quedarían sin organización (REQ-CORE-042).');
    }
}
