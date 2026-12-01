<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Contracts\Foundation\Application;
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
 * y no abre la conexión. «Atender una petición» es: no correr en consola (PHP-FPM, `artisan serve`) o haber
 * entrado en el enrutador y no haber terminado de responder (peticiones simuladas en tests).
 *
 * Al empezar una petición se purga la conexión: si ya estaba resuelta en el proceso (consola, tests, un servidor
 * de larga vida), la siguiente resolución vuelve a pasar por la guarda y no reutiliza la abierta.
 */
final class PlatformConnectionGuard
{
    public const CONNECTION = 'pgsql_platform';

    private bool $routing = false;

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
            $events->listen(Routing::class, static function () use ($guard, $db): void {
                $guard->routing = true;
                $db->purge(self::CONNECTION);
            });
            $events->listen(RequestHandled::class, static function () use ($guard): void {
                $guard->routing = false;
            });
        });
    }

    public function servingHttpRequest(): bool
    {
        return $this->routing || ! $this->app->runningInConsole();
    }
}
