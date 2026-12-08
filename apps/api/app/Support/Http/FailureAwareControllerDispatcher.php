<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Routing\Route;

/**
 * Como {@see FailureAwareCallableDispatcher}, para controladores. Cubre también la resolución de sus dependencias (un
 * `FormRequest` que lanza `HttpResponseException` al fallar la validación).
 */
final class FailureAwareControllerDispatcher implements ControllerDispatcher
{
    public function __construct(private readonly ControllerDispatcher $dispatcher, private readonly Container $container) {}

    public function dispatch(Route $route, $controller, $method)
    {
        try {
            return $this->dispatcher->dispatch($route, $controller, $method);
        } catch (HttpResponseException $e) {
            RequestFailure::mark($this->container->make('request'));

            throw $e;
        }
    }

    /** @return array<int, mixed> */
    public function getMiddleware($controller, $method)
    {
        return $this->dispatcher->getMiddleware($controller, $method);
    }
}
