<?php

use App\Support\Database\DeploymentGuard;
use App\Support\Database\DeploymentGuardFailed;
use App\Support\Database\DeploymentProcess;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;

// Paso 0.12 · REQ-CORE-931 y REQ-CORE-932 (issue #28, ADR-002 §2, D-50, DEC-41 A) · Guarda de entorno de despliegue y veto de
// credenciales privilegiadas por proceso. Pura: sin aplicación ni base de datos (la guarda no consulta nada, solo lee
// configuración y entorno). El arranque real, con procesos, está en `DeploymentGuardProcessTest`.

const DEPLOY_APP_KEY = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';   // 32 bytes sintéticos (AES-256-CBC); ningún secreto

/** @param array<string, mixed> $override  claves con punto => valor, aplicadas sobre una configuración de despliegue válida */
function deployConfig(array $override = []): Repository
{
    $config = new Repository([
        'app' => ['debug' => false, 'key' => DEPLOY_APP_KEY, 'cipher' => 'AES-256-CBC'],
        'database' => [
            'default' => 'pgsql',
            'connections' => [
                'sqlite' => ['driver' => 'sqlite'],   // otro driver: su `sslmode` no cuenta
                'pgsql' => ['driver' => 'pgsql', 'username' => 'horarios_app', 'sslmode' => 'require'],
                'pgsql_owner' => ['driver' => 'pgsql', 'username' => 'horarios_owner', 'sslmode' => 'verify-full'],
                'pgsql_platform' => ['driver' => 'pgsql', 'username' => 'horarios_platform', 'sslmode' => 'verify-ca'],
                'pgsql_resolver' => ['driver' => 'pgsql', 'username' => 'horarios_resolver', 'sslmode' => 'require'],
            ],
        ],
        'cache' => ['default' => 'redis'],
        'queue' => ['default' => 'database'],
    ]);
    foreach ($override as $key => $value) {
        $config->set($key, $value);
    }

    return $config;
}

/** @return list<string> */
function deployViolations(array $override = [], DeploymentProcess $process = DeploymentProcess::Http, array $environment = []): array
{
    return DeploymentGuard::violations(deployConfig($override), $process, $environment);
}

it('REQ-CORE-931 · control positivo: una configuración de despliegue válida no incumple ninguna condición, en todos los procesos', function (DeploymentProcess $process) {
    expect(deployViolations([], $process))->toBe([]);
    DeploymentGuard::assert(deployConfig(), $process, []);   // no lanza
})->with(DeploymentProcess::cases());

it('REQ-CORE-931 · cada condición de §6.6 incumplida pone la guarda en rojo, con su nombre', function (string $condition, array $override) {
    expect(deployViolations($override))->toContain($condition);
    expect(fn () => DeploymentGuard::assert(deployConfig($override), DeploymentProcess::Http, [], fn () => null))->toThrow(DeploymentGuardFailed::class);
})->with([
    'APP_DEBUG verdadero' => ['app.debug', ['app.debug' => true]],
    'APP_KEY vacía' => ['app.key', ['app.key' => '']],
    'APP_KEY ausente' => ['app.key', ['app.key' => null]],
    'APP_KEY con base64 inválido' => ['app.key', ['app.key' => 'base64:***no-es-base64***']],
    'APP_KEY con longitud inválida' => ['app.key', ['app.key' => 'base64:'.base64_encode('corta')]],
    'database.default sqlite (H-06)' => ['database.default', ['database.default' => 'sqlite']],
    'database.default distinto de pgsql' => ['database.default', ['database.default' => 'pgsql_owner']],
    'la conexión por defecto no es horarios_app' => ['database.default_role', ['database.connections.pgsql.username' => 'horarios_owner']],
    'sslmode prefer en la conexión por defecto' => ['database.sslmode.pgsql', ['database.connections.pgsql.sslmode' => 'prefer']],
    'sslmode disable en owner' => ['database.sslmode.pgsql_owner', ['database.connections.pgsql_owner.sslmode' => 'disable']],
    'sslmode allow en platform' => ['database.sslmode.pgsql_platform', ['database.connections.pgsql_platform.sslmode' => 'allow']],
    'sslmode ausente en resolver' => ['database.sslmode.pgsql_resolver', ['database.connections.pgsql_resolver.sslmode' => null]],
    'CACHE_STORE database' => ['cache.store', ['cache.default' => 'database']],
    'CACHE_STORE array' => ['cache.store', ['cache.default' => 'array']],
    'QUEUE_CONNECTION sync' => ['queue.connection', ['queue.default' => 'sync']],
    'QUEUE_CONNECTION redis' => ['queue.connection', ['queue.default' => 'redis']],
]);

it('REQ-CORE-931 · los tres sslmode admitidos (require, verify-ca, verify-full) y solo esos', function (string $mode, bool $accepted) {
    $violations = deployViolations(['database.connections.pgsql.sslmode' => $mode]);

    expect(in_array('database.sslmode.pgsql', $violations, true))->toBe(! $accepted);
})->with([['require', true], ['verify-ca', true], ['verify-full', true], ['prefer', false], ['allow', false], ['disable', false], ['', false]]);

it('REQ-CORE-931 · registra un evento con el nombre de la condición y nunca con su valor', function () {
    $secret = 'valor-secreto-que-no-debe-salir';
    $lines = [];

    try {
        DeploymentGuard::assert(
            deployConfig(['app.debug' => true, 'app.key' => $secret, 'database.connections.pgsql.sslmode' => $secret]),
            DeploymentProcess::Worker,
            ['DB_OWNER_PASSWORD' => $secret],
            function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
        );
        $this->fail('La guarda debía lanzar.');
    } catch (DeploymentGuardFailed $e) {
        expect($e->conditions)->toBe(['app.debug', 'app.key', 'database.sslmode.pgsql', 'credentials.owner'])
            ->and($e->getMessage())->toContain('app.debug')->not->toContain($secret);
    }

    $event = json_decode($lines[0], true);
    expect($lines)->toHaveCount(1)
        ->and($lines[0])->not->toContain($secret)
        ->and($event)->toMatchArray(['event' => 'deployment.guard_failed', 'process' => 'worker'])
        ->and($event['conditions'])->toBe(['app.debug', 'app.key', 'database.sslmode.pgsql', 'credentials.owner']);
});

it('REQ-CORE-931 · con APP_ENV local o testing la guarda no actúa; con cualquier otro valor (staging, production, desconocido) sí', function (string $environment, bool $applies) {
    expect(DeploymentGuard::applies($environment))->toBe($applies);
})->with([['local', false], ['testing', false], ['staging', true], ['production', true], ['prod', true], ['', true]]);

/** Aplicación mínima que declara su entorno y si corre en consola (sin arrancar proveedores). */
function deployApp(string $environment, bool $console, Repository $config): Application
{
    $app = new class(dirname(__DIR__, 2), $console) extends Application
    {
        public function __construct(string $basePath, private readonly bool $console)
        {
            parent::__construct($basePath);
        }

        public function runningInConsole(): bool
        {
            return $this->console;
        }
    };
    $app['env'] = $environment;
    $app->instance('config', $config);

    return $app;
}

it('REQ-CORE-931 · el arranque vigila HTTP, queue:work y schedule:work; no actúa en local ni testing; la consola de la lista cerrada la vigila el entrypoint', function () {
    $bad = deployConfig(['app.debug' => true]);
    $quiet = fn () => null;

    // HTTP (SAPI distinta de cli): falla.
    expect(fn () => DeploymentGuard::assertFor(deployApp('production', false, $bad), [], [], $quiet, 'frankenphp'))->toThrow(DeploymentGuardFailed::class);
    // Procesos largos de consola: fallan.
    foreach (['queue:work', 'queue:listen', 'schedule:work', 'schedule:run'] as $command) {
        expect(fn () => DeploymentGuard::assertFor(deployApp('staging', true, $bad), ['artisan', $command], [], $quiet, 'cli'))->toThrow(DeploymentGuardFailed::class);
    }
    // Entornos exentos: no actúa.
    foreach (['local', 'testing'] as $environment) {
        DeploymentGuard::assertFor(deployApp($environment, false, $bad), [], [], $quiet, 'frankenphp');
    }
    // Consola de la lista cerrada (`package:discover` en la construcción de la imagen, sin entorno): no la vigila el arranque.
    DeploymentGuard::assertFor(deployApp('production', true, $bad), ['artisan', 'package:discover'], [], $quiet, 'cli');
    // Y con la configuración válida, nada falla.
    DeploymentGuard::assertFor(deployApp('production', false, deployConfig()), [], [], $quiet, 'frankenphp');
    expect(true)->toBeTrue();
});

it('REQ-CORE-931 · M-1: en el arranque, opciones antes de la orden o una abreviatura de un proceso largo se vigilan', function (array $argv, string $process) {
    $bad = deployConfig(['app.debug' => true]);
    $lines = [];
    $report = function (string $line) use (&$lines): void {
        $lines[] = $line;
    };

    expect(fn () => DeploymentGuard::assertFor(deployApp('production', true, $bad), $argv, [], $report, 'cli'))->toThrow(DeploymentGuardFailed::class);
    expect(json_decode($lines[0], true)['process'])->toBe($process);
})->with([
    'opción antes' => [['artisan', '--no-interaction', 'queue:work'], 'worker'],
    'opción corta antes' => [['artisan', '-q', 'queue:work'], 'worker'],
    'abreviatura de queue:work' => [['artisan', 'queue:wo'], 'worker'],
    'abreviatura de schedule:work' => [['artisan', 'sched:work'], 'scheduler'],
]);

it('REQ-CORE-931 · M-1: el arranque no vigila la consola genérica ni órdenes desconocidas (route:list, tinker, about, sin orden); eso es de deployment:guard', function (array $argv) {
    $bad = deployConfig(['app.debug' => true]);
    $lines = [];
    $report = function (string $line) use (&$lines): void {
        $lines[] = $line;
    };

    foreach (['production', 'staging'] as $environment) {
        DeploymentGuard::assertFor(deployApp($environment, true, $bad), $argv, ['DB_OWNER_PASSWORD' => 'sintetico'], $report, 'cli');
    }
    expect($lines)->toBe([]);
})->with([
    'route:list' => [['artisan', 'route:list', '--json', '--env=production']],
    'tinker' => [['artisan', 'tinker', '--execute=1']],
    'about' => [['artisan', 'about', '--json']],
    'orden inexistente' => [['artisan', 'no:existe']],
    'schedule:list no es un proceso largo' => [['artisan', 'schedule:list']],
    'sin orden' => [['artisan']],
]);

it('REQ-CORE-932 · M-1: route:list y tinker no disparan la guarda de arranque pero deployment:guard (fromCommand) los clasifica como worker y veta credenciales', function (array $command) {
    $argv = array_slice($command, 1);
    $bad = deployConfig();

    // Arranque: nada, aunque el entorno traiga credenciales vetadas.
    DeploymentGuard::assertFor(deployApp('production', true, $bad), $argv, ['DB_OWNER_PASSWORD' => 'sintetico'], fn () => null, 'cli');

    // deployment:guard: worker estricto, así que la credencial vetada es un fallo.
    $process = DeploymentProcess::fromCommand($command);
    expect($process)->toBe(DeploymentProcess::Worker)
        ->and(DeploymentGuard::violations($bad, $process, ['DB_OWNER_PASSWORD' => 'sintetico']))->toBe(['credentials.owner']);
})->with([
    'route:list' => [['php', 'artisan', 'route:list', '--env=production']],
    'tinker' => [['php', 'artisan', 'tinker']],
]);

it('REQ-CORE-931 · B-3: HTTP se decide por la SAPI, no por runningInConsole()', function () {
    $bad = deployConfig(['app.debug' => true]);
    $quiet = fn () => null;
    $lines = [];
    $report = function (string $line) use (&$lines): void {
        $lines[] = $line;
    };

    // La aplicación dice que corre en consola, pero la SAPI es la de FrankenPHP: es HTTP y falla (con su proceso `http`).
    expect(fn () => DeploymentGuard::assertFor(deployApp('production', true, $bad), ['artisan', 'package:discover'], [], $report, 'frankenphp'))->toThrow(DeploymentGuardFailed::class)
        ->and(json_decode($lines[0], true)['process'])->toBe('http');
    // Y al revés: la aplicación dice que no es consola, pero la SAPI es cli con una orden de la lista cerrada: no actúa.
    DeploymentGuard::assertFor(deployApp('production', false, $bad), ['artisan', 'migrate'], [], $quiet, 'cli');
});

// -- Issue #135: `artisan --env=local` no apaga la guarda ------------------------------------------------------------------

it('REQ-CORE-931 · issue #135: el APP_ENV real del proceso cuenta aunque la aplicación diga local; basta un valor no exento', function (string $application, array $process, string $expected) {
    expect(DeploymentGuard::resolveEnvironment($application, $process))->toBe($expected)
        ->and(DeploymentGuard::applies($expected))->toBe(! in_array($expected, ['local', 'testing'], true));
})->with([
    'control positivo: ambos locales, la guarda no actúa' => ['local', ['APP_ENV' => 'local'], 'local'],
    'sin APP_ENV real: manda la aplicación (testing)' => ['testing', [], 'testing'],
    'aplicación local (--env=local), proceso production' => ['local', ['APP_ENV' => 'production'], 'production'],
    'aplicación testing (--env=testing), proceso staging' => ['testing', ['APP_ENV' => 'staging'], 'staging'],
    'aplicación production, proceso local' => ['production', ['APP_ENV' => 'local'], 'production'],
    'staging solo si todos los no exentos lo son' => ['staging', ['APP_ENV' => 'production'], 'production'],
    'APP_ENV vacío no cuenta' => ['local', ['APP_ENV' => ''], 'local'],
]);

it('REQ-CORE-931 · issue #135: con --env=local en la línea de órdenes, queue:work y schedule:work siguen vigilados si el proceso es production', function (string $command) {
    $bad = deployConfig(['app.debug' => true]);
    $argv = ['artisan', $command, '--env=local'];

    // Control positivo: la aplicación en local Y el proceso en local (desarrollo) no actúan.
    DeploymentGuard::assertFor(deployApp('local', true, $bad), $argv, ['APP_ENV' => 'local'], fn () => null, 'cli');

    // Sabotaje del arreglo: la aplicación dice local por `--env=local`, el proceso dice production.
    expect(fn () => DeploymentGuard::assertFor(deployApp('local', true, $bad), $argv, ['APP_ENV' => 'production'], fn () => null, 'cli'))
        ->toThrow(DeploymentGuardFailed::class);
})->with(['queue:work', 'schedule:work']);

it('REQ-CORE-931 · issue #135: HTTP con la aplicación en local y el proceso en staging falla', function () {
    $bad = deployConfig(['app.debug' => true]);

    expect(fn () => DeploymentGuard::assertFor(deployApp('local', false, $bad), [], ['APP_ENV' => 'staging'], fn () => null, 'frankenphp'))
        ->toThrow(DeploymentGuardFailed::class);
});

// -- REQ-CORE-932 -------------------------------------------------------------------------------------------------------

it('REQ-CORE-932 · HTTP y queue:work no arrancan con credenciales owner, platform o resolver ni con DB_URL en su entorno', function (DeploymentProcess $process, string $variable, string $condition) {
    expect(deployViolations([], $process, [$variable => 'sintetico']))->toBe([$condition]);
})->with(function () {
    foreach ([DeploymentProcess::Http, DeploymentProcess::Worker] as $process) {
        foreach ([
            'DB_OWNER_USERNAME' => 'credentials.owner', 'DB_OWNER_PASSWORD' => 'credentials.owner',
            'DB_PLATFORM_USERNAME' => 'credentials.platform', 'DB_PLATFORM_PASSWORD' => 'credentials.platform',
            'DB_RESOLVER_USERNAME' => 'credentials.resolver', 'DB_RESOLVER_PASSWORD' => 'credentials.resolver',
            'DB_URL' => 'credentials.db_url',
        ] as $variable => $condition) {
            yield $process->value.' · '.$variable => [$process, $variable, $condition];
        }
    }
});

it('REQ-CORE-932 · schedule:work admite DB_PLATFORM_* y no DB_OWNER_* ni DB_RESOLVER_*', function () {
    expect(deployViolations([], DeploymentProcess::Scheduler, ['DB_PLATFORM_USERNAME' => 'x', 'DB_PLATFORM_PASSWORD' => 'x']))->toBe([])
        ->and(deployViolations([], DeploymentProcess::Scheduler, ['DB_OWNER_PASSWORD' => 'x']))->toBe(['credentials.owner'])
        ->and(deployViolations([], DeploymentProcess::Scheduler, ['DB_RESOLVER_PASSWORD' => 'x']))->toBe(['credentials.resolver'])
        ->and(deployViolations([], DeploymentProcess::Scheduler, ['DB_OWNER_PASSWORD' => 'x', 'DB_PLATFORM_PASSWORD' => 'x', 'DB_RESOLVER_PASSWORD' => 'x']))
        ->toBe(['credentials.owner', 'credentials.resolver']);
});

it('REQ-CORE-932 · la consola (migraciones, comandos de plataforma) no tiene veto de credenciales privilegiadas, pero sí de DB_URL', function () {
    expect(deployViolations([], DeploymentProcess::Console, ['DB_OWNER_PASSWORD' => 'x', 'DB_PLATFORM_PASSWORD' => 'x', 'DB_RESOLVER_PASSWORD' => 'x', 'PGPASSWORD' => 'x']))->toBe([])
        ->and(deployViolations([], DeploymentProcess::Console, ['DB_URL' => 'x']))->toBe(['credentials.db_url']);
});

it('REQ-CORE-932 · una variable vacía no cuenta como credencial; una ajena, tampoco', function () {
    expect(deployViolations([], DeploymentProcess::Http, ['DB_OWNER_PASSWORD' => '', 'DB_URL' => '', 'DB_PASSWORD' => 'x', 'MY_DB_OWNER_X' => 'x']))->toBe([]);
});

it('REQ-CORE-932 · el proceso se deduce de la orden con la que arranca el contenedor', function (array $command, DeploymentProcess $expected) {
    expect(DeploymentProcess::fromCommand($command))->toBe($expected);
})->with([
    'frankenphp' => [['frankenphp', 'php-server', '--listen', ':8000'], DeploymentProcess::Http],
    'frankenphp con ruta' => [['/usr/local/bin/frankenphp', 'php-server'], DeploymentProcess::Http],
    'queue:work' => [['php', 'artisan', 'queue:work', '--tries=3'], DeploymentProcess::Worker],
    'queue:listen' => [['php', 'artisan', 'queue:listen'], DeploymentProcess::Worker],
    'schedule:work' => [['php', 'artisan', 'schedule:work'], DeploymentProcess::Scheduler],
    'migrate' => [['php', 'artisan', 'migrate', '--force', '--database=pgsql_owner'], DeploymentProcess::Console],
    'queue:failed (consola de plataforma)' => [['php', 'artisan', 'queue:failed'], DeploymentProcess::Console],
    'queue:retry (consola de plataforma)' => [['php', 'artisan', 'queue:retry', 'all'], DeploymentProcess::Console],
    'queue:forget (consola de plataforma)' => [['php', 'artisan', 'queue:forget', '1'], DeploymentProcess::Console],
    'queue:flush (consola de plataforma)' => [['php', 'artisan', 'queue:flush'], DeploymentProcess::Console],
    'queue:work sigue siendo worker con las demás queue:*' => [['php', 'artisan', 'queue:work'], DeploymentProcess::Worker],
    'otra orden (no clasificable)' => [['sh', '-c', 'echo'], DeploymentProcess::Worker],
    'sin orden' => [[], DeploymentProcess::Worker],
    // M-1: la consola es una lista cerrada; lo ilegible o desconocido es el veto más estricto.
    'opción antes de la orden' => [['php', 'artisan', '--no-interaction', 'queue:work'], DeploymentProcess::Worker],
    'opción corta antes de la orden' => [['php', 'artisan', '-q', 'queue:work'], DeploymentProcess::Worker],
    'opción antes del planificador' => [['php', 'artisan', '-q', 'schedule:work'], DeploymentProcess::Scheduler],
    'opción antes de una orden de la lista' => [['php', 'artisan', '--no-interaction', 'migrate', '--force'], DeploymentProcess::Console],
    'abreviatura de queue:work' => [['php', 'artisan', 'queue:wo'], DeploymentProcess::Worker],
    'abreviatura de schedule:work' => [['php', 'artisan', 'sched:work'], DeploymentProcess::Worker],
    'sh -c con queue:work' => [['sh', '-c', 'php artisan queue:work'], DeploymentProcess::Worker],
    'sh -c con migrate' => [['sh', '-c', 'php artisan migrate --force'], DeploymentProcess::Worker],
    'artisan sin orden' => [['php', 'artisan'], DeploymentProcess::Worker],
    'orden fuera de la lista' => [['php', 'artisan', 'tinker'], DeploymentProcess::Worker],
    'orden de plataforma' => [['php', 'artisan', 'roles:sync-templates'], DeploymentProcess::Console],
    'subproceso del planificador' => [['php', 'artisan', 'queue:prune-failed', '--hours=168'], DeploymentProcess::Console],
    'optimize' => [['php', 'artisan', 'optimize'], DeploymentProcess::Console],
    'package:discover' => [['php', 'artisan', 'package:discover', '--ansi'], DeploymentProcess::Console],
]);

it('REQ-CORE-932 · las credenciales se leen del entorno real del proceso (getenv, $_ENV y $_SERVER), no de env()', function () {
    putenv('DEPLOY_PROBE_GETENV=a');
    $_ENV['DEPLOY_PROBE_ENV'] = 'b';
    $_SERVER['DEPLOY_PROBE_SERVER'] = 'c';

    try {
        expect(DeploymentGuard::processEnvironment())->toMatchArray(['DEPLOY_PROBE_GETENV' => 'a', 'DEPLOY_PROBE_ENV' => 'b', 'DEPLOY_PROBE_SERVER' => 'c']);
    } finally {
        putenv('DEPLOY_PROBE_GETENV');
        unset($_ENV['DEPLOY_PROBE_ENV'], $_SERVER['DEPLOY_PROBE_SERVER']);
    }
});

// -- Revisión de seguridad (A-1, B-1, B-2) -------------------------------------------------------------------------------------

it('REQ-CORE-931 · A-1: una url no nula en cualquier conexión pone la guarda en rojo, con el nombre de la conexión y sin el valor, en todos los procesos', function (string $connection, DeploymentProcess $process) {
    $secret = 'postgres://horarios_owner:valor-secreto@host/db';
    $config = deployConfig(["database.connections.{$connection}.url" => $secret]);
    $lines = [];
    // El callback se crea FUERA de la función flecha: una `fn` captura `$lines` por valor y la referencia del `use (&$lines)`
    // interior apuntaría a su copia, no a esta variable (por eso `$lines[0]` llegaba vacío).
    $report = function (string $line) use (&$lines): void {
        $lines[] = $line;
    };

    expect(DeploymentGuard::violations($config, $process, []))->toBe(["database.url.{$connection}"]);
    expect(fn () => DeploymentGuard::assert($config, $process, [], $report))->toThrow(DeploymentGuardFailed::class);
    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toContain("database.url.{$connection}")->not->toContain('valor-secreto');
})->with(function () {
    foreach (['pgsql', 'pgsql_owner', 'pgsql_platform', 'pgsql_resolver', 'sqlite'] as $connection) {
        foreach (DeploymentProcess::cases() as $process) {
            yield $connection.' · '.$process->value => [$connection, $process];
        }
    }
});

it('REQ-CORE-931 · A-1: una url vacía o nula no cuenta', function () {
    expect(deployViolations(['database.connections.pgsql.url' => null]))->toBe([])
        ->and(deployViolations(['database.connections.pgsql.url' => '']))->toBe([]);
});

it('REQ-CORE-932 · A-1: DB_URL se veta en todos los procesos, también planificador y consola', function (DeploymentProcess $process) {
    expect(deployViolations([], $process, ['DB_URL' => 'sintetico']))->toBe(['credentials.db_url']);
})->with(DeploymentProcess::cases());

it('REQ-CORE-932 · B-1: una variable vetada cuenta si ALGUNA fuente la trae no vacía, en cualquier orden de fuentes', function (array $env, array $server, ?string $getenv) {
    $had = $_ENV['DB_URL'] ?? null;
    putenv($getenv === null ? 'DB_URL' : 'DB_URL='.$getenv);
    $_ENV['DB_URL'] = $env['v'];
    $_SERVER['DB_URL'] = $server['v'];

    try {
        expect(DeploymentGuard::processEnvironment()['DB_URL'] ?? '')->toBe('secreto-sintetico');
    } finally {
        putenv('DB_URL');
        $had === null ? $_ENV = array_diff_key($_ENV, ['DB_URL' => 1]) : $_ENV['DB_URL'] = $had;
        unset($_SERVER['DB_URL']);
    }
})->with([
    'getenv vacío, $_ENV vacío, $_SERVER con valor' => [['v' => ''], ['v' => 'secreto-sintetico'], ''],
    'getenv vacío, $_ENV con valor, $_SERVER vacío' => [['v' => 'secreto-sintetico'], ['v' => ''], ''],
    'getenv con valor, $_ENV vacío, $_SERVER vacío' => [['v' => ''], ['v' => ''], 'secreto-sintetico'],
]);

it('REQ-CORE-932 · B-2: las variables del cliente de PostgreSQL se vetan en HTTP, worker y planificador, y no en consola (la unidad de migraciones)', function (string $variable, DeploymentProcess $process, bool $vetoed) {
    expect(deployViolations([], $process, [$variable => 'sintetico']))->toBe($vetoed ? ['credentials.pg_client'] : []);
})->with(function () {
    foreach (['PGPASSWORD', 'PGUSER', 'PGSERVICE', 'PGPASSFILE', 'POSTGRES_PASSWORD'] as $variable) {
        foreach (DeploymentProcess::cases() as $process) {
            yield $variable.' · '.$process->value => [$variable, $process, $process !== DeploymentProcess::Console];
        }
    }
});

it('REQ-CORE-932 · B-2: PGHOST (no es una credencial) y una PG* vacía no se vetan', function () {
    expect(deployViolations([], DeploymentProcess::Http, ['PGHOST' => 'x', 'PGPASSWORD' => '']))->toBe([]);
});
