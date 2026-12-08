<?php

declare(strict_types=1);

namespace App\Support\Audit;

use RuntimeException;

/**
 * Lo que se quiere registrar no cumple el contrato de auditoría: política incompleta, código de evento, clave de
 * `context` o forma de `changes` fuera del registro (spec 0.9 DEC-95 a DEC-97; REQ-CORE-086 y 090). El mensaje nombra
 * columnas y claves, nunca valores.
 */
final class InvalidAuditData extends RuntimeException {}
