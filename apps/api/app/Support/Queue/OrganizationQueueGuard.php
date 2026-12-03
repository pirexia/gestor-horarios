<?php

declare(strict_types=1);

namespace App\Support\Queue;

use Illuminate\Contracts\Config\Repository;
use RuntimeException;

/**
 * Guarda de configuración de colas (ADR-002 §7; sec B1, db H6): la aplicación no arranca si
 *  - `queue.failed.driver` no es `database-uuids`: solo ese registro de fallos pasa por el proveedor que sanea
 *    `exception`; con `file`, `dynamodb` o `null` el texto saldría sin sanear (o se perdería el fallo);
 *  - una conexión de cola `database` usa una conexión de base de datos distinta de la por defecto: las colas deben ir por
 *    la misma conexión que el negocio, de modo que el trabajo, el borrado de su fila y la liberación del bloqueo
 *    compartan la transacción de `runFor()` (DEC-39). Con otra conexión el borrado quedaría fuera de ella.
 */
final class OrganizationQueueGuard
{
    public const FAILED_DRIVER = 'database-uuids';

    public static function assert(Repository $config): void
    {
        $driver = $config->get('queue.failed.driver');
        if ($driver !== self::FAILED_DRIVER) {
            throw new RuntimeException(sprintf(
                'queue.failed.driver debe ser «%s» (el que sanea exception), no «%s».',
                self::FAILED_DRIVER,
                is_string($driver) ? $driver : 'null',
            ));
        }

        $default = $config->get('database.default');
        foreach ((array) $config->get('queue.connections', []) as $name => $connection) {
            if (($connection['driver'] ?? null) !== 'database') {
                continue;
            }
            $used = $connection['connection'] ?? null;
            if ($used !== null && $used !== $default) {
                throw new RuntimeException(sprintf(
                    'La conexión de cola «%s» usa la conexión de base de datos «%s», distinta de la por defecto («%s»): el trabajo y su fila de jobs deben compartir transacción.',
                    $name,
                    is_string($used) ? $used : 'desconocida',
                    is_string($default) ? $default : 'desconocida',
                ));
            }
        }
    }
}
