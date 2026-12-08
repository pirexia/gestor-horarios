<?php

declare(strict_types=1);

namespace App\Support\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ¿La petición falló, y por tanto su transacción se revierte? (issue #96, decisión del usuario). Falla si se lanzó
 * CUALQUIER excepción (también validación, 401, 403 o 404) o si la respuesta es 5xx. Un 4xx devuelto con `return`, sin
 * excepción, no es un fallo.
 *
 * Laravel convierte la excepción en respuesta dentro del propio pipeline, así que quien envuelve la petición no la ve.
 * Se detecta por tres vías, porque ninguna cubre sola todos los casos del framework:
 *  - `respond()` del manejador de excepciones (`bootstrap/app.php`) marca la petición en TODO renderizado, sea cual sea
 *    la clase de la respuesta;
 *  - los despachadores de ruta marcan la `HttpResponseException` que `Route::run()` captura sin pasar por el manejador;
 *  - la propiedad `exception` que el pipeline de rutas deja en las respuestas de Laravel (respaldo del primero, que es
 *    un hueco único que otro `respond()` podría sustituir).
 */
final class RequestFailure
{
    private const ATTRIBUTE = 'app.request_failed';

    public static function mark(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, true);
    }

    public static function happened(Request $request, Response $response): bool
    {
        return $response->getStatusCode() >= 500
            || $request->attributes->get(self::ATTRIBUTE) === true
            || (property_exists($response, 'exception') && $response->exception !== null);
    }
}
