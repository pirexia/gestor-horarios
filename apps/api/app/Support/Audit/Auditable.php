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
     * Atributos cuya lectura se audita (DEC-100, REQ-CORE-091): fuera de `toArray()`/`toJson()` y accesibles solo después
     * de {@see AuditRecorder::recordRead()}. Su política de valores se declara aparte: un dato de salud es `oculto`.
     * Es obligatorio que cada uno figure en {@see self::auditValuePolicy()} como `oculto` y tenga el cast `encrypted`
     * (INV-008): lo exigen {@see AuditChanges::sensitiveViolations()} al escribir y el test de contrato.
     *
     * @return list<string>
     */
    public function sensitiveAttributes(): array;
}
