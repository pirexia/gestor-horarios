<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Audit\AuditExecution;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Abre la ejecución de auditoría de la petición (spec 0.9 DEC-101; ADR-004 §6; REQ-CORE-089): genera el `request_id` en el
 * servidor, ignora cualquier `X-Request-Id` del cliente y lo devuelve en la respuesta. Es el primer *middleware* global
 * para que también lo lleven el 401 y el 404.
 */
final class AssignRequestId
{
    public const HEADER = 'X-Request-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $execution = app(AuditExecution::class);

        return $execution->runHttp($request, static function () use ($execution, $request, $next): Response {
            $response = $next($request);
            $response->headers->set(self::HEADER, $execution->requestId());

            return $response;
        });
    }
}
