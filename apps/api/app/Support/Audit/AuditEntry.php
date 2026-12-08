<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * Fila de auditoría ya validada y codificada, a falta del identificador del objeto: tras la sentencia de negocio solo
 * queda el `INSERT` (ADR-004 §4).
 */
final class AuditEntry
{
    public function __construct(
        public readonly string $connection,
        public readonly int $organizationId,
        public readonly string $occurredAt,
        public readonly ?int $actorUserId,
        public readonly string $event,
        public readonly string $type,
        public readonly ?string $changes,
        public readonly ?string $context,
        public readonly string $requestId,
    ) {}
}
