<?php

declare(strict_types=1);

namespace App\Support\Modules\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base de los alias PROVISIONALES de middleware de módulo (spec 0.10, DEC-131): deniegan siempre, en todo entorno, con un
 * 403 de cuerpo traducido y SIN dato (fallo en cerrado, INV-002), como `DenyingRequestOrganizationResolver` del 0.7.
 * Ignoran sus parámetros: ni siquiera los leen. No se ejecuta nada de la ruta.
 */
abstract class DenyingMiddleware
{
    /** Clave de idioma del mensaje de denegación. */
    abstract protected function message(): string;

    public function handle(Request $request, Closure $next, string ...$parameters): Response
    {
        return new JsonResponse(['message' => $this->message()], Response::HTTP_FORBIDDEN);
    }
}
