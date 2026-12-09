<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Auditoria\Infrastructure;

use App\Support\Audit\AuditRegistry;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Fixtures\Modules\Auditoria\Models\AuditLine;

/**
 * Registro de auditoría del módulo de *fixtures*, como lo hará el proveedor de cada módulo desde el 1.1 (ADR-004 §1).
 * No es un `*ServiceProvider` a propósito: el autodescubrimiento de módulos de prueba tiene su lista cerrada.
 */
final class AuditoriaAudit
{
    public const PURPOSE = 'fixture.review';

    public static function register(AuditRegistry $registry): void
    {
        $registry->registerType('audit_probe_items', 'fixture_item', AuditItem::class);
        $registry->registerType('audit_probe_lines', 'fixture_line', AuditLine::class);
        $registry->registerCoverage('audit_probe_items', ['modelo' => AuditItem::class]);
        $registry->registerCoverage('audit_probe_lines', ['modelo' => AuditLine::class]);
        $registry->registerPurpose(self::PURPOSE);
        $registry->registerEvent('fixture.published', ['purpose' => 'code', 'count' => 'int', 'draft' => 'bool', 'batch' => 'ulid']);
    }
}
