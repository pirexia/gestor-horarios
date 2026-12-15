<?php

use Symfony\Component\Process\Process;

// Paso 0.12 · REQ-CORE-931 y REQ-CORE-932 (T) · La guarda con procesos reales: `php artisan deployment:guard -- <orden>` es lo que
// ejecuta el entrypoint de la imagen antes del proceso principal, y el arranque de `queue:work` la lleva dentro. Cada
// prueba lanza un `artisan` nuevo con `APP_ENV=production` (el entorno de la suite es `testing`, donde la guarda no actúa).
// Sin base de datos ni Redis: la guarda falla o pasa antes de abrir ninguna conexión.

const DEPLOY_PROCESS_SECRET = 'canario-que-no-debe-aparecer-en-ninguna-salida';

/**
 * Entorno de un despliegue válido para el hijo. Quita del heredado (el contenedor `tools` trae los cuatro roles) lo vetado,
 * para que cada prueba añada solo lo que quiere probar.
 *
 * @param  array<string, string|false>  $override
 * @return array<string, string|false>
 */
function deployChildEnvironment(array $override = []): array
{
    $clean = [];
    foreach (array_keys(getenv()) as $name) {
        if (preg_match('/^(DB_OWNER_|DB_PLATFORM_|DB_RESOLVER_)/', (string) $name) === 1 || in_array($name, ['DB_URL', 'PGPASSWORD', 'PGUSER', 'PGSERVICE', 'PGPASSFILE', 'POSTGRES_PASSWORD'], true)) {
            $clean[$name] = false;
        }
    }

    return [...$clean, ...[
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'DB_CONNECTION' => 'pgsql',
        'DB_USERNAME' => 'horarios_app',
        'DB_SSLMODE' => 'require',
        'CACHE_STORE' => 'redis',
        'QUEUE_CONNECTION' => 'database',
    ], ...$override];
}

/**
 * @param  list<string>  $arguments  argumentos de `php artisan`
 * @param  array<string, string|false>  $environment
 */
function deployArtisan(array $arguments, array $environment): Process
{
    $process = new Process([PHP_BINARY, 'artisan', ...$arguments], dirname(__DIR__, 2), $environment, null, 60);
    $process->run();

    return $process;
}

it('REQ-CORE-931 · control positivo: deployment:guard sale con 0 con un entorno de despliegue válido, para cada proceso', function (array $command) {
    $process = deployArtisan(['deployment:guard', '--', ...$command], deployChildEnvironment());

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());
})->with([
    'api' => [['frankenphp', 'php-server', '--listen', ':8000']],
    'worker' => [['php', 'artisan', 'queue:work']],
    'planificador' => [['php', 'artisan', 'schedule:work']],
    'migraciones' => [['php', 'artisan', 'migrate', '--force']],
]);

it('REQ-CORE-931 · deployment:guard sale con 1 y registra el nombre de la condición, sin su valor, por cada sabotaje', function (string $condition, array $environment) {
    $process = deployArtisan(['deployment:guard', '--', 'frankenphp', 'php-server'], deployChildEnvironment($environment));
    $output = $process->getErrorOutput().$process->getOutput();

    expect($process->getExitCode())->toBe(1, $output)
        ->and($output)->toContain('deployment.guard_failed')->toContain($condition)
        ->and($output)->not->toContain(DEPLOY_PROCESS_SECRET);
})->with([
    'APP_DEBUG verdadero' => ['app.debug', ['APP_DEBUG' => 'true']],
    'APP_KEY vacía' => ['app.key', ['APP_KEY' => '']],
    'APP_KEY inválida' => ['app.key', ['APP_KEY' => 'base64:'.DEPLOY_PROCESS_SECRET]],
    'DB_CONNECTION vacío (sqlite por defecto, H-06)' => ['database.default', ['DB_CONNECTION' => '']],
    'DB_SSLMODE prefer' => ['database.sslmode.pgsql', ['DB_SSLMODE' => 'prefer']],
    'CACHE_STORE database' => ['cache.store', ['CACHE_STORE' => 'database']],
    'QUEUE_CONNECTION sync' => ['queue.connection', ['QUEUE_CONNECTION' => 'sync']],
    'conexión por defecto sin ser horarios_app' => ['database.default_role', ['DB_USERNAME' => 'horarios_owner']],
]);

it('REQ-CORE-932 · deployment:guard rechaza una credencial privilegiada de más en API y worker, y admite DB_PLATFORM_* en el planificador', function (array $command, string $variable, int $expected) {
    $process = deployArtisan(['deployment:guard', '--', ...$command], deployChildEnvironment([$variable => DEPLOY_PROCESS_SECRET]));
    $output = $process->getErrorOutput().$process->getOutput();

    expect($process->getExitCode())->toBe($expected, $output)
        ->and($output)->not->toContain(DEPLOY_PROCESS_SECRET);
})->with([
    'API con DB_OWNER_PASSWORD' => [['frankenphp', 'php-server'], 'DB_OWNER_PASSWORD', 1],
    'API con DB_PLATFORM_PASSWORD' => [['frankenphp', 'php-server'], 'DB_PLATFORM_PASSWORD', 1],
    'API con DB_RESOLVER_PASSWORD' => [['frankenphp', 'php-server'], 'DB_RESOLVER_PASSWORD', 1],
    'API con DB_URL' => [['frankenphp', 'php-server'], 'DB_URL', 1],
    'API con PGPASSWORD' => [['frankenphp', 'php-server'], 'PGPASSWORD', 1],
    'worker con DB_URL' => [['php', 'artisan', 'queue:work'], 'DB_URL', 1],
    'planificador con DB_URL' => [['php', 'artisan', 'schedule:work'], 'DB_URL', 1],
    'consola (migrate) con DB_URL' => [['php', 'artisan', 'migrate'], 'DB_URL', 1],
    'worker con opción antes de la orden y DB_OWNER_PASSWORD' => [['php', 'artisan', '--no-interaction', 'queue:work'], 'DB_OWNER_PASSWORD', 1],
    'worker abreviado (queue:wo) con DB_OWNER_PASSWORD' => [['php', 'artisan', 'queue:wo'], 'DB_OWNER_PASSWORD', 1],
    'sh -c con DB_OWNER_PASSWORD' => [['sh', '-c', 'php artisan queue:work'], 'DB_OWNER_PASSWORD', 1],
    'worker con DB_PLATFORM_PASSWORD' => [['php', 'artisan', 'queue:work'], 'DB_PLATFORM_PASSWORD', 1],
    'planificador con DB_OWNER_PASSWORD' => [['php', 'artisan', 'schedule:work'], 'DB_OWNER_PASSWORD', 1],
    'planificador con DB_RESOLVER_PASSWORD' => [['php', 'artisan', 'schedule:work'], 'DB_RESOLVER_PASSWORD', 1],
    'planificador con DB_PLATFORM_PASSWORD' => [['php', 'artisan', 'schedule:work'], 'DB_PLATFORM_PASSWORD', 0],
    'migraciones con DB_OWNER_PASSWORD' => [['php', 'artisan', 'migrate'], 'DB_OWNER_PASSWORD', 0],
]);

it('REQ-CORE-931 · con APP_ENV local o testing deployment:guard no actúa, aunque todo esté mal', function (string $environment) {
    $process = deployArtisan(['deployment:guard', '--', 'frankenphp', 'php-server'], deployChildEnvironment([
        'APP_ENV' => $environment, 'APP_DEBUG' => 'true', 'APP_KEY' => '', 'DB_CONNECTION' => 'sqlite', 'DB_OWNER_PASSWORD' => DEPLOY_PROCESS_SECRET,
    ]));

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());
})->with(['local', 'testing']);

it('REQ-CORE-931 · queue:work no arranca con la guarda en rojo: sale con error sin tomar trabajos y registra la condición (el arranque la lleva dentro)', function () {
    $process = deployArtisan(['queue:work', '--once'], deployChildEnvironment(['APP_DEBUG' => 'true', 'DB_OWNER_PASSWORD' => DEPLOY_PROCESS_SECRET]));
    $output = $process->getErrorOutput().$process->getOutput();

    expect($process->getExitCode())->not->toBe(0)
        ->and($output)->toContain('deployment.guard_failed')->toContain('app.debug')->toContain('credentials.owner')
        ->and($output)->not->toContain(DEPLOY_PROCESS_SECRET);
});

it('REQ-CORE-932 · schedule:work con DB_OWNER_* no arranca (el arranque lo vigila); consola genérica con la configuración rota, no (la vigila el entrypoint)', function () {
    $scheduler = deployArtisan(['schedule:work'], deployChildEnvironment(['DB_OWNER_PASSWORD' => DEPLOY_PROCESS_SECRET]));
    expect($scheduler->getExitCode())->not->toBe(0)
        ->and($scheduler->getErrorOutput().$scheduler->getOutput())->toContain('credentials.owner');

    $console = deployArtisan(['package:discover'], deployChildEnvironment(['APP_DEBUG' => 'true']));
    expect($console->getExitCode())->toBe(0);
});

// Issue #135 · `--env=local` en la línea de órdenes cambia `$app->environment()` pero no el APP_ENV del contenedor: la guarda sigue
// actuando. Sin el arreglo (leer solo `$app->environment()`), estas tres órdenes salen con 0 o arrancan.
it('REQ-CORE-931 · issue #135: deployment:guard --env=local sale con 1 si el contenedor es de producción y su configuración es insegura', function () {
    $control = deployArtisan(['deployment:guard', '--env=local', '--', 'frankenphp', 'php-server'], deployChildEnvironment(['APP_ENV' => 'local', 'APP_DEBUG' => 'true']));
    expect($control->getExitCode())->toBe(0, 'control positivo: con APP_ENV=local real la guarda no actúa');

    $process = deployArtisan(['deployment:guard', '--env=local', '--', 'frankenphp', 'php-server'], deployChildEnvironment(['APP_DEBUG' => 'true']));
    $output = $process->getErrorOutput().$process->getOutput();

    expect($process->getExitCode())->toBe(1, $output)
        ->and($output)->toContain('deployment.guard_failed')->toContain('app.debug');
});

it('REQ-CORE-931 · issue #135: queue:work --env=local no arranca en un contenedor de producción con configuración insegura', function () {
    $process = deployArtisan(['queue:work', '--once', '--env=local'], deployChildEnvironment(['APP_DEBUG' => 'true', 'DB_OWNER_PASSWORD' => DEPLOY_PROCESS_SECRET]));
    $output = $process->getErrorOutput().$process->getOutput();

    expect($process->getExitCode())->not->toBe(0)
        ->and($output)->toContain('deployment.guard_failed')->toContain('credentials.owner')
        ->and($output)->not->toContain(DEPLOY_PROCESS_SECRET);
});
