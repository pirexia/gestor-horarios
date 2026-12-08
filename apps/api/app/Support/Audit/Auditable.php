<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * Contrato de un modelo auditable (INV-003; spec 0.9 DEC-93 y DEC-100; ADR-004 §2; REQ-CORE-084). Todo modelo de
 * organización y el modelo raíz lo implementan, con el *trait* {@see RecordsAudit}, que aporta el comportamiento y nunca
 * la política: a propósito no hay implementación por defecto.
 */
interface Auditable
{
    /**
     * Qué se registra de CADA columna de la tabla, salvo la clave, `organization_id`, `public_id`, `created_at` y
     * `updated_at`. El registrador redacta por encima los nombres de secreto (DEC-96) aunque aquí digan `valor`.
     *
     * @return array<string, AuditValue>
     */
    public function auditValuePolicy(): array;

    /**
     * Atributos cuya lectura se audita (DEC-100). La ocultación y la lectura auditada llegan con la entrega 2 del 0.9
     * (REQ-CORE-091).
     *
     * @return list<string>
     */
    public function sensitiveAttributes(): array;
}
