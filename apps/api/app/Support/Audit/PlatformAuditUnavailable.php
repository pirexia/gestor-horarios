<?php

declare(strict_types=1);

namespace App\Support\Audit;

use RuntimeException;

/**
 * No se puede escribir (o confirmar) una fila del rastro de plataforma (spec 0.9 §5.6; ADR-004 §10). Falla en cerrado: la
 * operación que iba a auditarse no empieza. El mensaje, traducido, no lleva valores, nombres ni datos de la fila.
 */
final class PlatformAuditUnavailable extends RuntimeException
{
    public static function atStart(): self
    {
        return new self(__('audit.console.platform_trail_unavailable'));
    }

    public static function atFinish(): self
    {
        return new self(__('audit.console.platform_trail_finish_failed'));
    }

    public static function inTransaction(): self
    {
        return new self(__('audit.console.platform_trail_in_transaction'));
    }
}
