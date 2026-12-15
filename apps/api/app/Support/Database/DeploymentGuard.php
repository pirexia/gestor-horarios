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

    /** Credenciales vetadas por tipo de proceso (REQ-CORE-932). `DB_URL` solo se veta en HTTP y `queue:work` (spec §6.6). */
    private const VETOED = [
        'http' => ['credentials.owner', 'credentials.platform', 'credentials.resolver', self::DB_URL_CONDITION],
        'worker' => ['credentials.owner', 'credentials.platform', 'credentials.resolver', self::DB_URL_CONDITION],
        'scheduler' => ['credentials.owner', 'credentials.resolver'],
        'console' => [],
    ];

    public static function applies(string $environment): bool
    {
        return ! in_array($environment, self::EXEMPT_ENVIRONMENTS, true);
    }

    /**
     * Arranque de la aplicación (`AppServiceProvider`): vigila los procesos largos, HTTP y `queue:work`/`schedule:work`. El
     * resto de la consola (también `package:discover` durante la construcción de la imagen, sin entorno) lo vigila el
     * *entrypoint* con `deployment:guard`.
     *
     * @param  list<string>|null  $argv
     * @param  array<string, string>|null  $environment
     */
    public static function assertFor(Application $app, ?array $argv = null, ?array $environment = null, ?Closure $report = null): void
    {
        if (! self::applies($app->environment())) {
            return;
        }

        $process = $app->runningInConsole()
            ? DeploymentProcess::fromArtisanCommand(($argv ?? self::argv())[1] ?? null)
            : DeploymentProcess::Http;

        if ($process === DeploymentProcess::Console) {
            return;
        }

        self::assert($app->make('config'), $process, $environment ?? self::processEnvironment(), $report);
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
                if (is_string($value) && is_string($name)) {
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
            foreach (self::PRIVILEGED_PREFIXES as $prefix => $condition) {
                if (str_starts_with($name, $prefix)) {
                    $present[$condition] = true;
                }
            }
        }

        $order = [...array_values(self::PRIVILEGED_PREFIXES), self::DB_URL_CONDITION];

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
