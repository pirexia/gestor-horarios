<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Routing\Events\Routing;

/**
 * Guarda de la conexión `pgsql_platform` (ADR-002 §2, REQ-CORE-032).
 *
 * `horarios_platform` tiene BYPASSRLS: solo comandos, tareas y jobs de plataforma, nunca una petición HTTP.
 * La conexión se resuelve a través de esta guarda, que lanza una excepción si el proceso atiende una petición
 * y no abre la conexión. «Atender una petición» es: no correr en consola (PHP-FPM, `artisan serve`) o que el
 * núcleo HTTP haya empezado a manejar una petición (`requestStartedAt()`, que también cubre un middleware global
 * y las peticiones simuladas de los tests).
 *
 * Limitación conocida: una conexión ya resuelta ANTES de la petición dentro del mismo proceso solo se purga al
 * entrar en el enrutador y al terminar; un middleware global que la use habiéndola resuelto antes no pasaría por
 * la guarda. En PHP-FPM no ocurre (un proceso por petición, fuera de consola).
 */
final class PlatformConnectionGuard
{
    public const CONNECTION = 'pgsql_platform';

    public function __construct(private readonly Application $app) {}

    public static function register(Application $app): void
    {
        $guard = new self($app);
        $app->instance(self::class, $guard);

        $app->booted(static function () use ($app, $guard): void {
            /** @var DatabaseManager $db */
            $db = $app->make('db');
            $db->extend(self::CONNECTION, static function (array $config, string $name) use ($app, $guard): Connection {
                if ($guard->servingHttpRequest()) {
                    throw PlatformConnectionForbidden::duringHttpRequest();
                }

                /** @var ConnectionFactory $factory */
                $factory = $app->make('db.factory');

                return $factory->make($config, $name);
            });

            $events = $app->make('events');
            // Una conexión resuelta antes (consola, tests) no debe reutilizarse dentro de una petición.
            $events->listen(Routing::class, static fn () => $db->purge(self::CONNECTION));
            $events->listen(RequestHandled::class, static fn () => $db->purge(self::CONNECTION));
        });
    }

    public function servingHttpRequest(): bool
    {
        if (! $this->app->runningInConsole()) {
            return true;
        }

        $kernel = $this->app->make(HttpKernelContract::class);

        return $kernel->requestStartedAt() !== null;
    }
}
