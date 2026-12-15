<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\NoPendingMigrations;

/**
 * Versión mínima de PostgreSQL en despliegue (D-43; spec 0.12 §6.8, REQ-CORE-933, OPEN-12-12 A).
 *
 * Todo entorno no exento exige 19.1 o posterior salvo `staging`, que admite la 19.0 mientras no exista la 19.1 (sin datos reales). La comprobación
 * cuelga de las migraciones (`MigrationsStarted` y `NoPendingMigrations`, esta última para que repetir la unidad de
 * migraciones sobre un servidor viejo también falle): si la versión es inferior, la orden falla antes de migrar y deja
 * el evento `deployment.postgres_version_too_low` (versión mínima y encontrada; no es ningún secreto).
 * Con `local` y `testing` no actúa.
 */
final class PostgresVersionGuard
{
    /** `server_version_num` mínimo en producción: 19.1. */
    public const MINIMUM_PRODUCTION = 190001;

    /** `server_version_num` mínimo en el resto de despliegues (staging): 19.0. */
    public const MINIMUM_STAGING = 190000;

    public static function register(Application $app): void
    {
        $app->make('events')->listen(
            [MigrationsStarted::class, NoPendingMigrations::class],
            static function (object $event) use ($app): void {
                // El entorno real del proceso cuenta además del de la aplicación: `--env=local` no apaga la guarda (issue #135).
                $environment = DeploymentGuard::resolveEnvironment($app->environment());
                if (! DeploymentGuard::applies($environment)) {
                    return;   // local y testing: ni siquiera se consulta la versión
                }

                $connection = $event instanceof MigrationsStarted && is_string($event->options['database'] ?? null)
                    ? $event->options['database']
                    : null;

                self::assertFor($environment, $app->make(PostgresServerVersion::class)->number($connection));
            },
        );
    }

    /** @param  (Closure(string): void)|null  $report */
    public static function assertFor(string $environment, int $versionNumber, ?Closure $report = null): void
    {
        if (! DeploymentGuard::applies($environment)) {
            return;
        }

        // Solo `staging` admite la 19.0; cualquier otro entorno no exento (production, prod, Production, live…) exige la 19.1 (M-2).
        $minimum = $environment === 'staging' ? self::MINIMUM_STAGING : self::MINIMUM_PRODUCTION;
        if ($versionNumber >= $minimum) {
            return;
        }

        $line = (string) json_encode([
            'event' => 'deployment.postgres_version_too_low',
            'environment' => $environment,
            'minimum' => $minimum,
            'found' => $versionNumber,
        ], JSON_UNESCAPED_SLASHES);
        $report !== null ? $report($line) : error_log($line);

        throw new DeploymentGuardFailed(['postgres.version'], 'versión de PostgreSQL');
    }
}
