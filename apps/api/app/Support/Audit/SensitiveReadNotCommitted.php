<?php

declare(strict_types=1);

namespace App\Support\Audit;

use RuntimeException;

/**
 * La petición registró una lectura sensible, su transacción se revierte y aun así la respuesta era de éxito: la fila
 * `read` no existiría y el dato saldría (spec 0.9 §5.4.3). Se sustituye por un error.
 */
final class SensitiveReadNotCommitted extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Respuesta descartada: la fila de lectura sensible no se confirma (INV-003).');
    }
}
