<?php

declare(strict_types=1);

namespace App\Support\Audit;

use RuntimeException;

/**
 * No se puede auditar en la misma transacción que el cambio (ADR-004 §4): sin contexto de organización, en una conexión
 * distinta de la del contexto o sin transacción abierta (por ejemplo, en una retrollamada `afterCommit`). Falla en
 * cerrado: no se escribe nada.
 */
final class AuditUnavailable extends RuntimeException
{
    public static function noContext(): self
    {
        return new self('Auditoría imposible: no hay contexto de organización.');
    }

    public static function foreignConnection(string $connection): self
    {
        return new self("Auditoría imposible: la conexión «{$connection}» no es la del contexto de organización.");
    }

    public static function noTransaction(): self
    {
        return new self('Auditoría imposible: no hay una transacción abierta en la conexión del contexto.');
    }
}
