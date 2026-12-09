<?php

declare(strict_types=1);

namespace App\Support\Audit;

use RuntimeException;

/**
 * Se intentó leer un atributo sensible sin su fila `read` en esta ejecución (spec 0.9 DEC-100; ADR-004 §8;
 * REQ-CORE-091): es un error de programación y el dato no sale. El mensaje no lleva valores.
 */
final class UnrecordedSensitiveRead extends RuntimeException
{
    public static function attribute(string $table, string $attribute): self
    {
        return new self("Lectura sensible sin registrar: «{$attribute}» de «{$table}» exige recordRead() antes (INV-003).");
    }
}
