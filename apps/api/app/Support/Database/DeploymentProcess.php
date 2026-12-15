<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * Tipo de proceso de la API que arranca (spec 0.12 §6.6, REQ-CORE-931 y 932): decide qué credenciales privilegiadas
 * se vetan en su entorno. Solo importa en despliegue (`DeploymentGuard`).
 */
enum DeploymentProcess: string
{
    /** Atiende peticiones HTTP (FrankenPHP). Sin ninguna credencial privilegiada ni `DB_URL`. */
    case Http = 'http';

    /** `queue:work` (y `queue:listen`, que lo lanza). Sin ninguna credencial privilegiada ni `DB_URL`. */
    case Worker = 'worker';

    /** `schedule:work` (y `schedule:run`, que este lanza). Admite `DB_PLATFORM_*`; no `DB_OWNER_*` ni `DB_RESOLVER_*`. */
    case Scheduler = 'scheduler';

    /** Cualquier otra orden de consola (migraciones, comandos de plataforma…): sin veto de credenciales (REQ-CORE-932). */
    case Console = 'console';

    private const WORKER_COMMANDS = ['queue:work', 'queue:listen'];

    private const SCHEDULER_COMMANDS = ['schedule:work', 'schedule:run'];

    /** Proceso que lanza una orden artisan (`$argv[1]`). */
    public static function fromArtisanCommand(?string $name): self
    {
        return match (true) {
            in_array($name, self::WORKER_COMMANDS, true) => self::Worker,
            in_array($name, self::SCHEDULER_COMMANDS, true) => self::Scheduler,
            default => self::Console,
        };
    }

    /**
     * Proceso de la línea de órdenes con la que arranca el contenedor (`CMD` tras el *entrypoint*): `frankenphp …` es HTTP;
     * `php artisan <orden> …` según la orden; cualquier otra cosa, consola.
     *
     * @param  list<string>  $command
     */
    public static function fromCommand(array $command): self
    {
        $program = isset($command[0]) ? basename($command[0]) : '';
        if ($program === 'frankenphp') {
            return self::Http;
        }

        foreach ($command as $index => $token) {
            if (basename($token) === 'artisan') {
                return self::fromArtisanCommand($command[$index + 1] ?? null);
            }
        }

        return self::Console;
    }
}
