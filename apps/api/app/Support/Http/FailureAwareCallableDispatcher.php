<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Routing\Contracts\CallableDispatcher;
use Illuminate\Routing\Route;

/**
 * Marca como fallida la petición cuya ruta (closure) lanza `HttpResponseException`: `Route::run()` la captura y
 * devuelve su respuesta sin pasar por el manejador de excepciones ({@see RequestFailure}). La excepción sigue igual.
 */
final class FailureAwareCallableDispatcher implements CallableDispatcher
{
    public function __construct(private readonly CallableDispatcher $dispatcher, private readonly Container $container) {}

    public function dispatch(Route $route, $callable)
    {
        try {
            return $this->dispatcher->dispatch($route, $callable);
        } catch (HttpResponseException $e) {
            RequestFailure::mark($this->container->make('request'));

            throw $e;
        }
    }
}
