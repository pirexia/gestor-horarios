<?php

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Fixtures\E2E\E2ESeedGuard;
use Tests\Fixtures\E2E\E2EServerDecision;

// Paso 0.7 · Servidor del E2E real y imagen de producción sin tests/ (DEC-30, DEC-43; REQ-CORE-050, REQ-CORE-054).

const E2E_VARIABLE = 'HORARIOS_E2E_ORGANIZATION_ID';

it('REQ-CORE-050 · sin variable no registra nada; con variable exige testing y un entero positivo', function () {
    expect(E2EServerDecision::organizationId(['APP_ENV' => 'testing']))->toBeNull()
        ->and(E2EServerDecision::organizationId(['APP_ENV' => 'local']))->toBeNull()       // sin variable, el entorno da igual
        ->and(E2EServerDecision::organizationId([]))->toBeNull()
        ->and(E2EServerDecision::organizationId(['APP_ENV' => 'testing', E2E_VARIABLE => '101']))->toBe(101);

    foreach (['local', 'production', 'staging', null] as $environment) {
        expect(fn () => E2EServerDecision::organizationId(['APP_ENV' => $environment, E2E_VARIABLE => '101']))
            ->toThrow(RuntimeException::class);
    }

    foreach (['', '0', '-1', 'abc', '1.5', '01', '1 ', ' 1', '9999999999999999999'] as $invalid) {
        expect(fn () => E2EServerDecision::organizationId(['APP_ENV' => 'testing', E2E_VARIABLE => $invalid]))
            ->toThrow(RuntimeException::class);
    }
});

it('REQ-CORE-050 · REQ-CORE-089 · el actor del E2E es opcional, solo en testing y entero positivo', function () {
    $variable = E2EServerDecision::ACTOR_VARIABLE;

    expect(E2EServerDecision::actorUserId(['APP_ENV' => 'testing']))->toBeNull()
        ->and(E2EServerDecision::actorUserId(['APP_ENV' => 'testing', $variable => '9101']))->toBe(9101)
        ->and(fn () => E2EServerDecision::actorUserId(['APP_ENV' => 'production', $variable => '9101']))->toThrow(RuntimeException::class)
        ->and(fn () => E2EServerDecision::actorUserId(['APP_ENV' => 'testing', $variable => '0']))->toThrow(RuntimeException::class);
});

/** @return list<string> ficheros de los directorios dados cuyo contenido menciona el texto. */
function e2eFilesMentioning(string $needle, string ...$directories): array
{
    $found = [];
    foreach ($directories as $directory) {
        if (! is_dir($directory)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                $found[] = $file->getPathname();
            }
        }
    }

    return $found;
}

it('REQ-CORE-050 · la variable del E2E no aparece fuera de tests/Fixtures/E2E ni de los workflows', function () {
    $directories = [base_path('app'), base_path('bootstrap'), base_path('config'), base_path('routes'), base_path('database'), base_path('resources'), base_path('public')];

    expect(e2eFilesMentioning('HORARIOS_E2E_', ...$directories))->toBe([]);

    // Control positivo: el detector encuentra la variable donde sí vive.
    expect(e2eFilesMentioning('HORARIOS_E2E_', base_path('tests/Fixtures/E2E')))->not->toBe([]);
});

it('REQ-CORE-054 · el workflow del E2E real usa APP_ENV=testing, el router del E2E y la cola database real', function () {
    $path = base_path('../../.github/workflows/ci-e2e-real.yml');
    if (! is_file($path)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $workflow = (string) file_get_contents($path);

    expect($workflow)->toContain('APP_ENV: testing')->toContain('tests/Fixtures/E2E/start.sh')->toContain('E2E_MANIFEST')
        ->toContain('QUEUE_CONNECTION: database')->not->toContain('QUEUE_CONNECTION: sync')->not->toContain('APP_ENV: local');
});

it('REQ-CORE-050 · DEC-43: routes/ no contiene nada de pruebas y la imagen de producción no lleva tests/', function () {
    $containerPath = base_path('../../infra/containers/api/Containerfile');
    if (! is_file($containerPath)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $ignore = preg_split('/\R/', (string) file_get_contents(base_path('.dockerignore')));
    $containerfile = (string) file_get_contents($containerPath);

    expect(file_exists(base_path('routes/testing.php')))->toBeFalse()
        ->and($ignore)->toContain('tests')->toContain('phpunit.xml')->toContain('.phpunit.result.cache')
        // La etapa `build` falla si .dockerignore deja pasar tests/ (comprobación explícita).
        ->and($containerfile)->toContain('[ -e tests ] || [ -e phpunit.xml ]');

    // El job image-prod de CI ejecuta de verdad la comprobación sobre la imagen construida (pasos del YAML, no un comentario)
    // y un control positivo que debe fallar (E3, B4).
    $steps = Yaml::parse((string) file_get_contents(base_path('../../.github/workflows/ci-api.yml')))['jobs']['image-prod']['steps'];
    $runs = array_values(array_filter(array_map(fn (array $step) => $step['run'] ?? null, $steps)));
    $realCheck = array_values(array_filter($runs, fn (string $run) => str_contains($run, 'docker run') && str_contains($run, 'check-prod-image.sh') && str_contains($run, 'horarios-api:prod-check')));
    $control = array_values(array_filter($runs, fn (string $run) => str_contains($run, '.env.testing') && str_contains($run, 'auth.json') && str_contains($run, 'tests')));
    expect($realCheck)->toHaveCount(1)->and($control)->toHaveCount(1);

    // El control exige el código de salida EXACTO 1 y que cada cadena esperada aparezca en la salida (no «distinto de 0»).
    expect($control[0])->toContain('"$status" != 1');
    expect($control[0])->toContain('grep -qF "contiene $expected (DEC-43)"')
        ->toContain('for expected in "tests" ".env" ".env.testing" "auth.json" ".git"; do');

    $script = (string) file_get_contents(base_path('../../infra/containers/api/check-prod-image.sh'));
    foreach (['tests', 'phpunit.xml', 'phpunit.xml.dist', '.phpunit.result.cache', 'routes/testing.php', '.env', 'vendor/pestphp', 'vendor/phpunit', 'auth.json', '.git', '.env.*'] as $path) {
        expect($script)->toContain($path);
    }
    foreach (['.env', '.env.*', '!.env.example', 'auth.json', '.git'] as $line) {
        expect($ignore)->toContain($line);
    }
});

/**
 * Levanta el router del E2E (`php -S`) con el entorno dado, hace un GET y lo apaga.
 *
 * @param  array<string, string|false>  $environment
 * @return array{0: int, 1: string} estado HTTP y cuerpo
 */
function e2eServerGet(array $environment, string $path): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    $server = new Process(
        [PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', 'public', 'tests/Fixtures/E2E/server.php'],
        base_path(),
        array_merge([E2E_VARIABLE => false, 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'APP_DEBUG' => 'false'], $environment),
    );
    $server->start();

    try {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10, 'header' => "Accept: application/json\r\n"]]);
        $body = false;
        for ($i = 0; $i < 50 && $body === false; $i++) {
            usleep(200_000);
            $body = @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
        }
        expect($body)->not->toBeFalse();   // el servidor arrancó

        preg_match('#HTTP/\S+ (\d{3})#', $http_response_header[0], $m);

        return [(int) $m[1], $body];
    } finally {
        $server->stop(1);
    }
}

it('REQ-CORE-050 · REQ-CORE-054 · el router sin variable sirve la aplicación sin rutas de prueba', function () {
    [$status, $body] = e2eServerGet(['APP_ENV' => 'testing'], '/api/_testing/probe-parents');
    [$health] = e2eServerGet(['APP_ENV' => 'testing'], '/api/health');

    expect($status)->toBe(404)->and($body)->not->toContain('data')->and($health)->toBe(200);
});

it('REQ-CORE-050 · el router con variable y entorno distinto de testing, o con valor inválido, no atiende (500)', function (array $environment) {
    [$status, $body] = e2eServerGet($environment, '/api/health');

    expect($status)->toBe(500)->and($body)->not->toContain('ok');
})->with([
    'entorno local' => [['APP_ENV' => 'local', E2E_VARIABLE => '101']],
    'entorno production' => [['APP_ENV' => 'production', E2E_VARIABLE => '101']],
    'valor no numérico' => [['APP_ENV' => 'testing', E2E_VARIABLE => 'abc']],
    'valor cero' => [['APP_ENV' => 'testing', E2E_VARIABLE => '0']],
]);

it('REQ-CORE-054 · el router con variable válida en testing registra las rutas de prueba con la organización del servidor', function () {
    // Organización inexistente: la ruta existe y responde 200 con la lista vacía (ninguna fila de A ni de B).
    [$status, $body] = e2eServerGet(['APP_ENV' => 'testing', E2E_VARIABLE => '999999'], '/api/_testing/probe-parents');

    expect($status)->toBe(200)->and(json_decode($body, true))->toBe(['data' => []]);
});

it('REQ-CORE-054 · la siembra solo corre en testing, contra una base _test o _e2e y en un servidor local', function () {
    $ok = ['APP_ENV' => 'testing', 'DB_DATABASE' => 'horarios_e2e', 'DB_HOST' => '127.0.0.1'];

    expect(E2ESeedGuard::refusal($ok))->toBeNull()
        ->and(E2ESeedGuard::refusal(['DB_DATABASE' => 'horarios_test', 'DB_HOST' => 'postgres'] + $ok))->toBeNull();

    foreach ([['APP_ENV' => 'local'], ['DB_DATABASE' => 'horarios'], ['DB_DATABASE' => 'horarios_test_prod'], ['DB_HOST' => 'db.example.com'], ['DB_HOST' => ''], ['DB_HOST' => '10.0.0.5']] as $override) {
        expect(E2ESeedGuard::refusal($override + $ok))->toBeString();
    }
});

it('REQ-CORE-054 · seed.php se niega a correr contra un servidor que no es local, antes de abrir ninguna conexión', function () {
    $process = new Process([PHP_BINARY, 'tests/Fixtures/E2E/seed.php'], base_path(), [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'horarios_test', 'DB_HOST' => 'db.example.com', 'E2E_MANIFEST' => sys_get_temp_dir().'/no-debe-existir.json',
    ]);
    $process->run();

    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('DB_HOST debe ser local')
        ->and(file_exists(sys_get_temp_dir().'/no-debe-existir.json'))->toBeFalse();
});

it('REQ-CORE-054 · start.sh se niega a arrancar las APIs con credenciales de owner o de plataforma, o sin manifiesto', function (array $environment, string $message) {
    $manifest = tempnam(sys_get_temp_dir(), 'e2e');
    file_put_contents($manifest, '{"organizations":{"A":{"internalId":1},"B":{"internalId":2}}}');

    $process = new Process(['bash', 'tests/Fixtures/E2E/start.sh'], base_path(), array_merge(
        ['APP_ENV' => 'testing', 'E2E_TEST_HARNESS' => '1', 'E2E_ENV_DIR' => base_path('tests/Fixtures'), 'E2E_MANIFEST' => $manifest, 'E2E_PORT_A' => '1', 'E2E_PORT_B' => '2', 'DB_OWNER_USERNAME' => false, 'DB_OWNER_PASSWORD' => false, 'DB_PLATFORM_USERNAME' => false, 'DB_PLATFORM_PASSWORD' => false, 'DB_RESOLVER_USERNAME' => false, 'DB_RESOLVER_PASSWORD' => false],
        $environment,
    ));
    $process->run();
    unlink($manifest);

    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain($message);
})->with([
    'owner' => [['DB_OWNER_PASSWORD' => 'x'], 'DB_OWNER_PASSWORD'],
    'plataforma' => [['DB_PLATFORM_USERNAME' => 'x'], 'DB_PLATFORM_USERNAME'],
    'resolutor' => [['DB_RESOLVER_PASSWORD' => 'x'], 'DB_RESOLVER_PASSWORD'],
    'sin manifiesto' => [['E2E_MANIFEST' => '/no/existe.json'], 'no existe el manifiesto'],
]);

it('REQ-CORE-054 · compose: solo e2e-seed y e2e-console reciben credenciales de owner y plataforma, nunca e2e-api', function () {
    $path = base_path('../../compose.yaml');
    if (! is_file($path)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $services = Yaml::parse((string) file_get_contents($path))['services'];
    $credentials = ['DB_OWNER_USERNAME', 'DB_OWNER_PASSWORD', 'DB_PLATFORM_USERNAME', 'DB_PLATFORM_PASSWORD', 'DB_RESOLVER_USERNAME', 'DB_RESOLVER_PASSWORD'];

    // Prefijo de caché propio del E2E: no comparte claves de Redis con la API de desarrollo.
    expect($services['e2e-api']['environment']['CACHE_PREFIX'])->toBe('horarios-e2e')
        ->and($services['e2e-seed']['environment']['CACHE_PREFIX'])->toBe('horarios-e2e')
        ->and($services['api']['environment']['CACHE_PREFIX'])->not->toBe('horarios-e2e');

    expect(array_keys($services['e2e-seed']['environment']))->toContain(...$credentials)
        ->and(array_intersect($credentials, array_keys($services['e2e-api']['environment'])))->toBe([]);

    // Cuarto rol (D-50): solo `tools`, `e2e-seed` y `e2e-console` reciben `DB_RESOLVER_*`; ni la API, ni el worker, ni el planificador, ni e2e-api.
    $resolver = ['DB_RESOLVER_USERNAME', 'DB_RESOLVER_PASSWORD'];
    $receivers = array_keys(array_filter($services, fn (array $service) => array_intersect($resolver, array_keys($service['environment'] ?? [])) !== []));
    expect($receivers)->toEqualCanonicalizing(['tools', 'e2e-seed', 'e2e-console'])
        ->and($receivers)->not->toContain('e2e-api');
});

it('REQ-CORE-054 · workflow: las credenciales de owner y plataforma solo existen en el paso de siembra y en el de consola', function () {
    $path = base_path('../../.github/workflows/ci-e2e-real.yml');
    if (! is_file($path)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $job = Yaml::parse((string) file_get_contents($path))['jobs']['e2e-real'];
    $withCredentials = static fn (array $step): bool => preg_grep('/^DB_(OWNER|PLATFORM|RESOLVER)_/', array_keys($step['env'] ?? [])) !== [];

    expect(array_keys($job['env']))->not->toContain('DB_OWNER_USERNAME')->not->toContain('DB_PLATFORM_USERNAME')->not->toContain('DB_RESOLVER_USERNAME');

    $holders = array_values(array_filter($job['steps'], $withCredentials));
    $seeding = array_values(array_filter($holders, fn (array $step) => str_contains($step['run'] ?? '', 'tests/Fixtures/E2E/seed.php')));
    $console = array_values(array_filter($holders, fn (array $step) => str_contains($step['run'] ?? '', 'test:e2e:real:consola') && isset($step['env']['E2E_CONSOLE']) && str_contains($step['env']['E2E_CONSOLE'], 'tests/Fixtures/E2E/console.php')));

    // Exactamente dos pasos con credenciales: siembra y consola; ninguno más.
    expect($holders)->toHaveCount(2)
        ->and($seeding)->toHaveCount(1)
        ->and($seeding[0]['run'])->not->toContain('composer')
        ->and($console)->toHaveCount(1);

    // El resto, incluido el Playwright normal, ni credenciales ni E2E_CONSOLE.
    $normal = array_values(array_filter($job['steps'], fn (array $step) => str_contains($step['run'] ?? '', 'test:e2e:real:sin-consola')));
    expect($normal)->toHaveCount(1)
        ->and($withCredentials($normal[0]))->toBeFalse()
        ->and(array_keys($normal[0]['env']))->not->toContain('E2E_CONSOLE');
    foreach ($job['steps'] as $step) {
        if ($step !== $seeding[0] && $step !== $console[0]) {
            expect($withCredentials($step))->toBeFalse();
        }
    }
});

it('REQ-CORE-054 · start.sh se niega a arrancar si .env o .env.testing definen credenciales de owner o de plataforma (sin mostrar el valor)', function (string $file, string $line) {
    $dir = sys_get_temp_dir().'/e2e-env-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/'.$file, "APP_NAME=x\n# DB_OWNER_PASSWORD=comentada\n{$line}\n");
    $manifest = tempnam(sys_get_temp_dir(), 'e2e');
    file_put_contents($manifest, '{"organizations":{"A":{"internalId":1},"B":{"internalId":2}}}');

    $process = new Process(['bash', 'tests/Fixtures/E2E/start.sh'], base_path(), [
        'APP_ENV' => 'testing', 'E2E_TEST_HARNESS' => '1', 'E2E_ENV_DIR' => $dir, 'E2E_MANIFEST' => $manifest, 'E2E_PORT_A' => '1', 'E2E_PORT_B' => '2',
        'DB_OWNER_USERNAME' => false, 'DB_OWNER_PASSWORD' => false, 'DB_PLATFORM_USERNAME' => false, 'DB_PLATFORM_PASSWORD' => false, 'DB_RESOLVER_USERNAME' => false, 'DB_RESOLVER_PASSWORD' => false,
    ]);
    $process->run();
    array_map('unlink', glob($dir.'/.env*') ?: []);
    rmdir($dir);
    unlink($manifest);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain($file)->and($process->getErrorOutput())->not->toContain('secreto-sintetico');
})->with([
    '.env con owner' => ['.env', 'DB_OWNER_PASSWORD=secreto-sintetico'],
    '.env.testing con plataforma' => ['.env.testing', 'DB_PLATFORM_USERNAME=secreto-sintetico'],
    '.env con export' => ['.env', 'export DB_PLATFORM_PASSWORD=secreto-sintetico'],
    '.env con usuario owner' => ['.env', 'DB_USERNAME="horarios_owner"'],
    '.env con usuario plataforma' => ['.env', "DB_USERNAME='horarios_platform'"],
    '.env con resolutor' => ['.env', 'DB_RESOLVER_PASSWORD=secreto-sintetico'],
    '.env con usuario resolutor' => ['.env', 'DB_USERNAME="horarios_resolver"'],
    '.env con DB_URL' => ['.env', 'DB_URL=postgres://secreto-sintetico@host/db'],
]);

it('REQ-CORE-054 · start.sh no admite E2E_ENV_DIR fuera de los tests (APP_ENV=testing y E2E_TEST_HARNESS=1) y funciona desde cualquier directorio', function (array $environment) {
    $manifest = tempnam(sys_get_temp_dir(), 'e2e');
    file_put_contents($manifest, '{"organizations":{"A":{"internalId":1},"B":{"internalId":2}}}');

    $process = new Process(['bash', base_path('tests/Fixtures/E2E/start.sh')], sys_get_temp_dir(), array_merge(
        ['E2E_ENV_DIR' => base_path('tests/Fixtures'), 'E2E_MANIFEST' => $manifest, 'E2E_PORT_A' => '1', 'E2E_PORT_B' => '2', 'DB_OWNER_USERNAME' => false, 'DB_OWNER_PASSWORD' => false, 'DB_PLATFORM_USERNAME' => false, 'DB_PLATFORM_PASSWORD' => false, 'DB_RESOLVER_USERNAME' => false, 'DB_RESOLVER_PASSWORD' => false],
        $environment,
    ));
    $process->run();
    unlink($manifest);

    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('E2E_ENV_DIR solo se admite en los tests');
})->with([
    'sin arnés' => [['APP_ENV' => 'testing']],
    'fuera de testing' => [['APP_ENV' => 'local', 'E2E_TEST_HARNESS' => '1']],
]);

it('REQ-CORE-054 · start.sh busca el .env en la raíz de la API aunque se lance desde otro directorio', function () {
    $script = (string) file_get_contents(base_path('tests/Fixtures/E2E/start.sh'));

    expect($script)->toContain('BASH_SOURCE[0]')->toContain('cd "$api_root"')->toContain('env_dir="$api_root"');
});

it('REQ-CORE-050 · check-prod-image.sh detecta tests, phpunit, .env, .env.*, auth.json y .git y acepta un árbol limpio con .env.example', function () {
    $script = base_path('../../infra/containers/api/check-prod-image.sh');
    if (! is_file($script)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $make = function (array $paths): string {
        $dir = sys_get_temp_dir().'/prod-'.bin2hex(random_bytes(4));
        mkdir($dir.'/app', 0777, true);
        foreach ($paths as $path) {
            str_ends_with($path, '/') ? mkdir($dir.'/'.$path, 0777, true) : touch($dir.'/'.$path);
        }

        return $dir;
    };
    $run = function (string $dir) use ($script): Process {
        $process = new Process(['sh', $script, $dir]);
        $process->run();
        exec('rm -rf '.escapeshellarg($dir));

        return $process;
    };

    expect($run($make(['.env.example', 'composer.json']))->getExitCode())->toBe(0);

    // Enlaces simbólicos, también rotos: `.env` -> /dev/null y `.env.local` -> fichero ausente.
    foreach (['.env' => '/dev/null', '.env.local' => '/no/existe', 'auth.json' => '/no/existe'] as $name => $target) {
        $dir = $make([]);
        symlink($target, $dir.'/'.$name);
        $result = $run($dir);
        expect($result->getExitCode())->toBe(1, $name)->and($result->getErrorOutput())->toContain($name);
    }

    foreach (['tests/', 'phpunit.xml', 'phpunit.xml.dist', '.phpunit.result.cache', 'routes/testing.php', '.env', '.env.testing', '.env.production', 'auth.json', '.git/', 'vendor/pestphp/', 'vendor/phpunit/'] as $path) {
        $dir = $make([]);
        is_dir(dirname($dir.'/'.$path)) || mkdir(dirname($dir.'/'.$path), 0777, true);
        str_ends_with($path, '/') ? mkdir($dir.'/'.$path, 0777, true) : touch($dir.'/'.$path);
        $result = $run($dir);
        expect($result->getExitCode())->toBe(1, $path)->and($result->getErrorOutput())->toContain('DEC-43');
    }
});

it('REQ-CORE-029 · workflow ci-api: las credenciales de owner y plataforma solo existen en el paso de tests', function () {
    $path = base_path('../../.github/workflows/ci-api.yml');
    if (! is_file($path)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $job = Yaml::parse((string) file_get_contents($path))['jobs']['api'];
    $withCredentials = static fn (array $step): bool => preg_grep('/^DB_(OWNER|PLATFORM|RESOLVER)_/', array_keys($step['env'] ?? [])) !== [];

    expect(array_keys($job['env']))->not->toContain('DB_OWNER_USERNAME')->not->toContain('DB_PLATFORM_USERNAME')->not->toContain('DB_RESOLVER_USERNAME');

    $steps = array_values(array_filter($job['steps'], $withCredentials));
    expect($steps)->toHaveCount(1)->and($steps[0]['run'])->toBe('composer test');
});
