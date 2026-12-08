<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/** Se renderiza como respuesta de Symfony, sin `withException()`: el pipeline no puede marcarla (issue #96). */
final class ProbeRenderableException extends RuntimeException
{
    public function render(): Response
    {
        return new Response('rechazado', 409, ['X-Probe' => 'si']);
    }
}
