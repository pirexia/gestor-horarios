<?php

declare(strict_types=1);

namespace App\Support\Audit;

/** Política de valores de una columna (spec 0.9 DEC-93 y DEC-96). */
enum AuditValue: string
{
    /** Se registra el valor anterior y el posterior. */
    case Valor = 'valor';

    /** Solo se registra que cambió. */
    case Oculto = 'oculto';
}
