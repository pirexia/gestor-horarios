<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad de la API en TODAS las respuestas, también `/api/health`, los errores 404 y 500 (spec 0.12 §6.7,
 * REQ-CORE-935). Se emiten desde la aplicación y no desde el punto de entrada, para poder probarlas en CI.
 * Las respuestas son JSON y nunca se incrustan: la CSP lo prohíbe todo. `Cache-Control: no-store` va en todas las
 * respuestas (las de la API llevan datos o estado, y ninguna debe quedar en una caché intermedia ni del navegador); Symfony
 * puede añadir `, private` al valor al preparar la respuesta.
 * HSTS no va aquí: lo emite el punto que termina TLS (0.13).
 */
final class SecurityHeaders
{
    /** @var array<string, string> */
    public const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
        'Referrer-Policy' => 'same-origin',
        'Cache-Control' => 'no-store',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
