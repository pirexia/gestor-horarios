<?php

declare(strict_types=1);

namespace App\Support\Audit;

use RuntimeException;

/**
 * Sentencia de escritura sobre un modelo auditable que no viene de una operación de instancia con sus ganchos: masiva,
 * silenciosa o con los eventos desactivados (spec 0.9 DEC-99; ADR-004 §3 y §5; REQ-CORE-088). Se lanza ANTES de
 * escribir. El mensaje no lleva valores.
 */
final class UnauditedWrite extends RuntimeException
{
    public static function statement(string $table, string $method): self
    {
        return new self("Escritura sin auditoría rechazada: «{$method}» sobre «{$table}» sin operación de instancia auditada (INV-003).");
    }
}
