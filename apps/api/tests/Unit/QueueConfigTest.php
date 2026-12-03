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
