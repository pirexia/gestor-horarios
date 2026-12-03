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
 * También la prohíbe mientras el worker ejecuta un trabajo de organización (DEC-41, REQ-CORE-056): solo los jobs de la
 * lista cerrada de plataforma pueden usarla. Tras cada trabajo se purga (`JobAttempted`), para que uno de organización no
 * herede una conexión ya resuelta por uno de plataforma.
 *
 * Limitación conocida: una conexión ya resuelta ANTES de la petición dentro del mismo proceso solo se purga al
 * entrar en el enrutador y al terminar; un middleware global que la use habiéndola resuelto antes no pasaría por
 * la guarda. En PHP-FPM no ocurre (un proceso por petición, fuera de consola).
 */
final class PlatformConnectionGuard
{
    public const CONNECTION = 'pgsql_platform';

    /** Rol de PostgreSQL de esa conexión (ADR-002 D1). */
    public const ROLE = 'horarios_platform';

    /** Trabajos de organización en curso en este proceso (DEC-41, REQ-CORE-056); lo fijan y limpian los manejadores del worker. */
    private int $organizationJobs = 0;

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

                if ($guard->processingOrganizationJob()) {
                    throw PlatformConnectionForbidden::duringOrganizationJob();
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

    /** Un trabajo de organización entra en ejecución (DEC-41): hasta que salga, `pgsql_platform` no puede resolverse. */
    public function enterOrganizationJob(): void
    {
        // Una conexión resuelta ANTES (fuera de un trabajo) no debe heredarla el trabajo de organización (sec B3).
        if ($this->organizationJobs === 0) {
            $this->app->make('db')->purge(self::CONNECTION);
        }

        $this->organizationJobs++;
    }

    public function leaveOrganizationJob(): void
    {
        $this->organizationJobs = max(0, $this->organizationJobs - 1);
    }

    public function processingOrganizationJob(): bool
    {
        return $this->organizationJobs > 0;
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
