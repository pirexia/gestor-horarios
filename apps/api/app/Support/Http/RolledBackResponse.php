<?php

declare(strict_types=1);

namespace App\Support\Http;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saca una respuesta de error de la transacción de la petición revirtiéndola (issue #96): se lanza dentro de
 * `runFor()` y se captura justo fuera, que devuelve la respuesta intacta. Es control de flujo: nunca se registra.
 */
final class RolledBackResponse extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct();
    }
}
