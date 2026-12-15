<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Encryption\Encrypter;

/**
 * Guarda de entorno de despliegue (spec 0.12 §6.6, REQ-CORE-931 y 932; issue #28).
 *
 * Se aplica cuando `APP_ENV` no es `local` ni `testing`. Si alguna condición falla, el proceso no arranca (excepción en el
 * arranque de HTTP, `queue:work` y `schedule:work`; código de salida distinto de cero en `deployment:guard`, que ejecuta
 * el *entrypoint* de la imagen antes del proceso principal) y registra un evento `deployment.guard_failed` con el NOMBRE de
 * cada condición, nunca con valores. Se suma a las guardas de caché y de colas, no las sustituye.
 *
 * Vive en `App\Support\Database` porque nombra las credenciales privilegiadas (`DB_OWNER_*`…), que solo este espacio puede
 * mencionar (REQ-CORE-031). Lee el entorno real del proceso (`getenv`, `$_ENV`, `$_SERVER`), no `env()`: con la
 * configuración en caché (REQ-CORE-934) `env()` fuera de `config/` devuelve `null`.
 */
final class DeploymentGuard
{
    /** Entornos en los que la guarda no actúa. Cualquier otro valor (incluido uno desconocido) cuenta como despliegue. */
    public const EXEMPT_ENVIRONMENTS = ['local', 'testing'];

    /** `sslmode` admitidos (OPEN-12-18 A): el texto claro (`disable`, `allow`, `prefer`) no. */
    public const ACCEPTED_SSLMODES = ['require', 'verify-ca', 'verify-full'];

    /** Rol de la conexión por defecto: el único con RLS efectiva (ADR-002 D1). */
    public const APP_ROLE = 'horarios_app';

    /** Prefijo de variable de entorno → condición. */
    private const PRIVILEGED_PREFIXES = [
        'DB_OWNER_' => 'credentials.owner',
        'DB_PLATFORM_' => 'credentials.platform',
        'DB_RESOLVER_' => 'credentials.resolver',
    ];

    public const DB_URL_CONDITION = 'credentials.db_url';

    /**
     * Variables del cliente de PostgreSQL (libpq) que aportan usuario o contraseña por fuera de la configuración
     * (hallazgo B-2): se vetan en HTTP, worker y planificador. La unidad de migraciones es consola y no pasa por ahí.
     */
    public const PG_CLIENT_VARIABLES = ['PGPASSWORD', 'PGUSER', 'PGSERVICE', 'PGPASSFILE', 'POSTGRES_PASSWORD'];

    public const PG_CLIENT_CONDITION = 'credentials.pg_client';

    /** Condición de configuración, independiente del proceso: una `url` en una conexión pisa usuario y contraseña (A-1). */
    public const DATABASE_URL_CONDITION = 'database.url';

    /** Credenciales vetadas por tipo de proceso (REQ-CORE-932). `DB_URL` se veta en todos (también `database.url`, A-1). */
    private const VETOED = [
        'http' => ['credentials.owner', 'credentials.platform', 'credentials.resolver', self::DB_URL_CONDITION, self::PG_CLIENT_CONDITION],
        'worker' => ['credentials.owner', 'credentials.platform', 'credentials.resolver', self::DB_URL_CONDITION, self::PG_CLIENT_CONDITION],
        'scheduler' => ['credentials.owner', 'credentials.resolver', self::DB_URL_CONDITION, self::PG_CLIENT_CONDITION],
        'console' => [self::DB_URL_CONDITION],
    ];

    public static function applies(string $environment): bool
    {
        return ! in_array($environment, self::EXEMPT_ENVIRONMENTS, true);
    }

    /**
     * Entorno que decide si la guarda actúa (issue #135): el de la aplicación Y el `APP_ENV` REAL del proceso. `$app->environment()`
     * puede cambiarlo el que lanza la orden (`artisan --env=local`, que además lee `.env.local`) y apagaría la guarda en un
     * contenedor de producción; el entorno real (`getenv`, `$_ENV`, `$_SERVER`) no lo cambia ninguna opción de línea de órdenes.
     * Basta UN valor no exento, de cualquier fuente, para que la guarda actúe: nunca gana el más permisivo.
     *
     * Devuelve el valor no exento más estricto (`staging` solo si todos los no exentos lo son, porque solo él admite PostgreSQL
     * 19.0; `PostgresVersionGuard`), o el de la aplicación si todos son exentos. No cubre la exención de `APP_ENV=local` real:
     * una imagen de despliegue con `APP_ENV=local` sigue exenta hasta que se decida la marca de imagen (M-3).
     *
     * @param  array<string, string>|null  $processEnvironment  por omisión, el entorno real del proceso
     */
    public static function resolveEnvironment(string $applicationEnvironment, ?array $processEnvironment = null): string
    {
        $candidates = [$applicationEnvironment];
        if ($processEnvironment === null) {
            foreach ([getenv(), $_ENV, $_SERVER] as $source) {
                $value = $source['APP_ENV'] ?? null;
                if (is_string($value) && $value !== '') {
                    $candidates[] = $value;
                }
            }
        } elseif (($processEnvironment['APP_ENV'] ?? '') !== '') {
            $candidates[] = $processEnvironment['APP_ENV'];
        }

        $deployable = array_values(array_filter($candidates, self::applies(...)));
        if ($deployable === []) {
            return $applicationEnvironment;
        }

        foreach ($deployable as $candidate) {
            if ($candidate !== 'staging') {
                return $candidate;
            }
        }

        return 'staging';
    }

    /**
     * Arranque de la aplicación (`AppServiceProvider`): vigila los procesos largos, HTTP y `queue:work`/`schedule:work`. El
     * resto de la consola (también `package:discover` durante la construcción de la imagen, sin entorno) lo vigila el
     * *entrypoint* con `deployment:guard`.
     *
     * HTTP es todo lo que no corre con la SAPI `cli` (ni `phpdbg`): FrankenPHP, `cli-server`… (B-3). `runningInConsole()` no
     * sirve: un valor de configuración o una variable de entorno puede alterarlo. Si la guarda falla en HTTP, la excepción la
     * renderiza `bootstrap/app.php` como un 503 mínimo con las cabeceras de seguridad (M-4).
     *
     * @param  list<string>|null  $argv  como `$_SERVER['argv']`: el guion en `[0]`, la orden y sus opciones detrás
     * @param  array<string, string>|null  $environment
     */
    public static function assertFor(Application $app, ?array $argv = null, ?array $environment = null, ?Closure $report = null, ?string $sapi = null): void
    {
        $environment ??= self::processEnvironment();
        if (! self::applies(self::resolveEnvironment($app->environment(), $environment))) {
            return;
        }

        if (in_array($sapi ?? PHP_SAPI, ['cli', 'phpdbg'], true)) {
            // Solo los procesos largos de consola. La consola genérica (`route:list`, `tinker`, `about`…) y lo desconocido no
            // se vigilan aquí: la clasificación estricta («lo no listado es worker») es de `deployment:guard`, que recibe la
            // orden real del contenedor.
            $process = DeploymentProcess::longRunningFromArtisanArguments(array_slice($argv ?? self::argv(), 1));
            if ($process === null) {
                return;
            }
        } else {
            $process = DeploymentProcess::Http;
        }

        self::assert($app->make('config'), $process, $environment, $report);
    }

    /**
     * @param  array<string, string>  $environment  variables del proceso (nombre => valor)
     * @param  (Closure(string): void)|null  $report  recibe la línea del evento; por omisión, el registro de errores del proceso
     *
     * @throws DeploymentGuardFailed
     */
    public static function assert(Repository $config, DeploymentProcess $process, array $environment, ?Closure $report = null): void
    {
        $conditions = self::violations($config, $process, $environment);
        if ($conditions === []) {
            return;
        }

        $line = (string) json_encode([
            'event' => 'deployment.guard_failed',
            'process' => $process->value,
            'conditions' => $conditions,
        ], JSON_UNESCAPED_SLASHES);
        $report !== null ? $report($line) : error_log($line);

        throw new DeploymentGuardFailed($conditions);
    }

    /**
     * Nombres de las condiciones incumplidas (vacío si todo está bien). Nunca devuelve valores.
     *
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    public static function violations(Repository $config, DeploymentProcess $process, array $environment): array
    {
        $failed = [];

        if ((bool) $config->get('app.debug')) {
            $failed[] = 'app.debug';
        }

        if (! self::validAppKey($config->get('app.key'), (string) $config->get('app.cipher', 'AES-256-CBC'))) {
            $failed[] = 'app.key';
        }

        $default = $config->get('database.default');
        if ($default !== 'pgsql') {
            $failed[] = 'database.default';
        }

        // La conexión por defecto debe ser la de `horarios_app`: con otro rol la RLS no protegería.
        $defaultRole = is_string($default) ? $config->get("database.connections.{$default}.username") : null;
        if ($defaultRole !== self::APP_ROLE) {
            $failed[] = 'database.default_role';
        }

        foreach ((array) $config->get('database.connections', []) as $name => $connection) {
            if (is_array($connection) && ($connection['driver'] ?? null) === 'pgsql'
                && ! in_array($connection['sslmode'] ?? null, self::ACCEPTED_SSLMODES, true)) {
                $failed[] = 'database.sslmode.'.$name;
            }
        }

        // Laravel aplica `url` al ABRIR la conexión y pisa usuario y contraseña: la comprobación del rol de arriba no la ve
        // (A-1). Ninguna conexión de aplicación admite `url` en despliegue, venga de `DB_URL` o de cualquier otro origen.
        foreach ((array) $config->get('database.connections', []) as $name => $connection) {
            if (is_array($connection) && ($connection['url'] ?? null) !== null && $connection['url'] !== '') {
                $failed[] = self::DATABASE_URL_CONDITION.'.'.$name;
            }
        }

        if ($config->get('cache.default') !== 'redis') {
            $failed[] = 'cache.store';
        }

        if ($config->get('queue.default') !== 'database') {
            $failed[] = 'queue.connection';
        }

        return [...$failed, ...self::presentVetoedCredentials($process, $environment)];
    }

    /**
     * Entorno real del proceso: variables que el contenedor recibe (Podman) o que un `.env` cargó. Se mira todo porque una
     * credencial vetada es un fallo vengan de donde vengan.
     *
     * @return array<string, string>
     */
    public static function processEnvironment(): array
    {
        $environment = [];
        foreach ([getenv(), $_ENV, $_SERVER] as $source) {
            foreach ($source as $name => $value) {
                // Si ALGUNA fuente trae valor no vacío, la variable cuenta como presente: no gana la última (B-1).
                if (is_string($value) && is_string($name) && ($value !== '' || ! isset($environment[$name]))) {
                    $environment[$name] = $value;
                }
            }
        }

        return $environment;
    }

    /** @return list<string> */
    private static function argv(): array
    {
        $argv = $_SERVER['argv'] ?? [];

        return is_array($argv) ? array_values(array_map('strval', $argv)) : [];
    }

    /**
     * @param  array<string, string>  $environment
     * @return list<string>
     */
    private static function presentVetoedCredentials(DeploymentProcess $process, array $environment): array
    {
        $vetoed = self::VETOED[$process->value];
        $present = [];

        foreach ($environment as $name => $value) {
            if ($value === '') {
                continue;   // una variable vacía no transporta ninguna credencial
            }
            if ($name === 'DB_URL') {
                $present[self::DB_URL_CONDITION] = true;

                continue;
            }
            if (in_array($name, self::PG_CLIENT_VARIABLES, true)) {
                $present[self::PG_CLIENT_CONDITION] = true;

                continue;
            }
            foreach (self::PRIVILEGED_PREFIXES as $prefix => $condition) {
                if (str_starts_with($name, $prefix)) {
                    $present[$condition] = true;
                }
            }
        }

        $order = [...array_values(self::PRIVILEGED_PREFIXES), self::DB_URL_CONDITION, self::PG_CLIENT_CONDITION];

        return array_values(array_filter(
            $order,
            static fn (string $condition): bool => isset($present[$condition]) && in_array($condition, $vetoed, true),
        ));
    }

    private static function validAppKey(mixed $key, string $cipher): bool
    {
        if (! is_string($key) || $key === '') {
            return false;
        }

        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        return $raw !== false && Encrypter::supported($raw, $cipher);
    }
}
