<?php

use Symfony\Component\Process\Process;

// Paso 0.7 · config/queue.php (DEC-44, REQ-CORE-029): sin DB_CONNECTION el almacén de fallos y de lotes NO cae a sqlite.

it('REQ-CORE-029 · sin DB_CONNECTION, queue.failed.database y queue.batching.database valen pgsql (DEC-44)', function () {
    // Proceso aparte, sin cargar .env ni la aplicación: solo evalúa el fichero de configuración con la variable ausente.
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; $c = require "config/queue.php"; echo json_encode([$c["failed"]["database"], $c["batching"]["database"]]);'],
        dirname(__DIR__, 2),
        ['DB_CONNECTION' => false],
    );
    $process->mustRun();

    expect(json_decode($process->getOutput(), true))->toBe(['pgsql', 'pgsql']);
});

it('REQ-CORE-011 · sin DB_QUEUE_CONNECTION la cola database usa la conexión por defecto (null), y sin QUEUE_CONNECTION la cola por defecto es database (db H6, sec B2)', function () {
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; $c = require "config/queue.php"; echo json_encode([$c["connections"]["database"]["connection"], $c["default"]]);'],
        dirname(__DIR__, 2),
        ['DB_QUEUE_CONNECTION' => false, 'QUEUE_CONNECTION' => false],
    );
    $process->mustRun();

    expect(json_decode($process->getOutput(), true))->toBe([null, 'database']);
});

it('REQ-CORE-040 · QUEUE_CONNECTION=sync no aparece fuera de testing: el driver sync queda fuera del contrato de jobs (sec B2)', function () {
    $root = dirname(__DIR__, 4);
    // En el contenedor de desarrollo solo se monta apps/api: allí se comprueba `.env.example`; en CI, el repositorio entero.
    $files = array_filter(array_merge([$root.'/compose.yaml', dirname(__DIR__, 2).'/.env.example'], glob($root.'/.github/workflows/*.yml') ?: []), 'is_file');
    // El E2E real (ci-e2e-real.yml) sigue en `local` hasta el tramo 3c (DEC-31: pasa a APP_ENV=testing); entonces se quita de aquí.
    $pending3c = ['.github/workflows/ci-e2e-real.yml'];

    $offenders = [];
    foreach ($files as $file) {
        $content = (string) file_get_contents($file);
        $relative = str_replace([$root.'/', dirname(__DIR__, 2).'/'], ['', 'apps/api/'], $file);
        if (preg_match('/QUEUE_CONNECTION\s*[:=]\s*["\']?sync/', $content) === 1
            && preg_match('/APP_ENV\s*[:=]\s*["\']?testing/', $content) !== 1
            && ! in_array($relative, $pending3c, true)) {
            $offenders[] = $relative;
        }
    }

    expect(count($files))->toBeGreaterThanOrEqual(1)
        ->and($offenders)->toBe([]);
});
