<?php

declare(strict_types=1);

namespace App\Support\Queue\Failed;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use Illuminate\Support\Facades\Date;

/**
 * Proveedor de fallos que sanea `exception` antes de insertar (ADR-002 §7.6, DEC-37, DEC-38, REQ-CORE-043).
 *
 * Extiende el de Laravel (`database-uuids`, sin dependencia nueva) y solo cambia `log()`; la conexión la pone la
 * configuración (`queue.failed.database`): `horarios_app` al insertar desde el worker, que solo tiene INSERT.
 */
final class SanitizingFailedJobProvider extends DatabaseUuidFailedJobProvider
{
    public function __construct(ConnectionResolverInterface $resolver, string $database, string $table, private readonly Config $config)
    {
        parent::__construct($resolver, $database, $table);
    }

    public function log($connection, $queue, $payload, $exception)
    {
        $max = (int) $this->config->get('organizations.queue.failed_exception_max_bytes', 16384);

        // Misma inserción que el proveedor de Laravel, con el texto ya saneado en lugar de `(string) $exception`.
        $this->getTable()->insert([
            'uuid' => $uuid = json_decode($payload, true)['uuid'],
            'connection' => $connection,
            'queue' => $queue,
            'payload' => $payload,
            'exception' => ExceptionSanitizer::sanitize($exception, $max),
            'failed_at' => Date::now(),
        ]);

        return $uuid;
    }
}
