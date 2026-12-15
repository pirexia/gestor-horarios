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

    /** `queue:work` (y `queue:listen`), y toda orden fuera de la lista cerrada de `Console` o ilegible. Sin credencial privilegiada ni `DB_URL`. */
    case Worker = 'worker';

    /** `schedule:work` (y `schedule:run`, que este lanza). Admite `DB_PLATFORM_*`; no `DB_OWNER_*` ni `DB_RESOLVER_*`. */
    case Scheduler = 'scheduler';

    /**
     * Lista CERRADA de órdenes de consola sin veto de credenciales (REQ-CORE-932): migraciones, cachés, la propia guarda y
     * las órdenes de plataforma del repositorio (incluidas las que lanza el planificador como subproceso). Cualquier otra
     * orden, o una que no se pueda leer, se trata como `Worker`, el veto más estricto.
     */
    case Console = 'console';

    private const WORKER_COMMANDS = ['queue:work', 'queue:listen'];

    private const SCHEDULER_COMMANDS = ['schedule:work', 'schedule:run'];

    /** Órdenes exactas de la lista cerrada de consola; además `migrate*` y `optimize*` (ver `isConsoleCommand`). */
    private const CONSOLE_COMMANDS = [
        'deployment:guard', 'package:discover',
        'config:cache', 'config:clear', 'modules:cache', 'modules:clear',
        'organizations:purge-queue', 'roles:sync-templates',
        'queue:prune-failed', 'queue:prune-batches',   // las lanza `schedule:run` como subproceso (routes/console.php)
        // Consola de plataforma (horarios-consola.sh; decisión del usuario, 2026-12-15, OPEN-12-11): gestionan `failed_jobs`, no procesan trabajos.
        'queue:failed', 'queue:retry', 'queue:forget', 'queue:flush',
    ];

    /**
     * Proceso que lanza una orden artisan a partir de los argumentos que siguen a `artisan`. Se ignoran las opciones (tokens
     * que empiezan por `-`) para localizar la orden y se compara el nombre completo: una abreviatura (`queue:wo`) o una orden
     * ilegible no está en la lista cerrada y cuenta como `Worker`.
     *
     * @param  list<string>  $arguments
     */
    public static function fromArtisanArguments(array $arguments): self
    {
        $name = null;
        foreach ($arguments as $token) {
            if (! str_starts_with($token, '-')) {
                $name = $token;
                break;
            }
        }

        return match (true) {
            $name === null => self::Worker,
            in_array($name, self::SCHEDULER_COMMANDS, true) => self::Scheduler,
            in_array($name, self::WORKER_COMMANDS, true) => self::Worker,
            self::isConsoleCommand($name) => self::Console,
            default => self::Worker,
        };
    }

    /**
     * Proceso LARGO que una orden artisan lanzará, o `null` si no lo es: es lo único que vigila el arranque de la aplicación
     * (`AppServiceProvider`), que no debe tocar la consola genérica (`route:list`, `tinker`, `about`…) ni órdenes que no
     * conoce. Distinto de `fromArtisanArguments`, cuya clasificación estricta («lo no listado es `Worker`») solo la aplica
     * `deployment:guard` desde el entrypoint, que recibe la orden real del contenedor.
     *
     * Se ignoran las opciones y se acepta una abreviatura de Symfony (cada segmento prefijo del segmento de la orden, p. ej.
     * `queue:wo`, `q:w`, `sched:work`). Sin el registro de órdenes no se puede saber si es inequívoca, así que ante la duda se
     * vigila (falla en cerrado); lo que escape a la abreviatura lo veta igualmente el entrypoint.
     *
     * @param  list<string>  $arguments
     */
    public static function longRunningFromArtisanArguments(array $arguments): ?self
    {
        $name = null;
        foreach ($arguments as $token) {
            if (! str_starts_with($token, '-')) {
                $name = $token;
                break;
            }
        }
        if ($name === null) {
            return null;
        }

        foreach (self::SCHEDULER_COMMANDS as $command) {
            if (self::matchesCommand($name, $command)) {
                return self::Scheduler;
            }
        }
        foreach (self::WORKER_COMMANDS as $command) {
            if (self::matchesCommand($name, $command)) {
                return self::Worker;
            }
        }

        return null;
    }

    /** `$name` es `$command` o una abreviatura suya: mismos segmentos, cada uno prefijo no vacío del correspondiente. */
    private static function matchesCommand(string $name, string $command): bool
    {
        $given = explode(':', $name);
        $full = explode(':', $command);
        if (count($given) !== count($full)) {
            return false;
        }
        foreach ($given as $i => $segment) {
            if ($segment === '' || ! str_starts_with($full[$i], $segment)) {
                return false;
            }
        }

        return true;
    }

    private static function isConsoleCommand(string $name): bool
    {
        return in_array($name, self::CONSOLE_COMMANDS, true)
            || $name === 'migrate' || str_starts_with($name, 'migrate:')
            || $name === 'optimize' || str_starts_with($name, 'optimize:');
    }

    /**
     * Proceso de la línea de órdenes con la que arranca el contenedor (`CMD` tras el *entrypoint*): `frankenphp …` es HTTP;
     * `php artisan <orden> …` según la orden; cualquier otra cosa (`sh -c "…"`, sin `artisan`) no se puede clasificar y
     * cuenta como `Worker`.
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
                return self::fromArtisanArguments(array_slice($command, $index + 1));
            }
        }

        return self::Worker;
    }
}
