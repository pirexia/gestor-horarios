<?php

use Symfony\Component\Process\Process;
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
        ->and($ignore)->toContain('tests')->toContain('phpunit.xml')
        // La etapa `build` falla si .dockerignore deja pasar tests/ (comprobación explícita).
        ->and($containerfile)->toContain('[ -e tests ] || [ -e phpunit.xml ]');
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
