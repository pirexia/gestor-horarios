<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Contracts\CallableDispatcher;
use Illuminate\Routing\Contracts\ControllerDispatcher;

/** Registro de lo que la transacción por petición necesita del enrutador ({@see RequestFailure}). */
final class RequestTransaction
{
    public static function register(Application $app): void
    {
        $app->extend(CallableDispatcher::class, static fn (CallableDispatcher $dispatcher, Application $app) => new FailureAwareCallableDispatcher($dispatcher, $app));
        $app->extend(ControllerDispatcher::class, static fn (ControllerDispatcher $dispatcher, Application $app) => new FailureAwareControllerDispatcher($dispatcher, $app));
    }
}
