<?php

declare(strict_types=1);

namespace App\Support\Organization;

use RuntimeException;

/**
 * La transacción de `runFor()` quedó abortada por un error SQL que alguien capturó (issue #95, H-03 del ADR-004).
 * PostgreSQL convertiría el COMMIT en ROLLBACK sin avisar, así que se lanza en lugar de dar el trabajo por guardado.
 * No arrastra el error original ni lleva SQL o valores.
 *
 * Quien necesite capturar un error SQL y seguir, lo hace dentro de una transacción anidada (`transaction()`, punto de
 * guardado) y captura FUERA de ella.
 */
final class TransactionAborted extends RuntimeException
{
    public static function make(): self
    {
        return new self('La transacción de la organización quedó abortada por un error SQL capturado: no se ha guardado nada.');
    }
}
