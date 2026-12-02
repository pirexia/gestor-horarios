<?php

// Paso 0.7 · La suite no hereda cola ni sesiones del entorno de desarrollo (issue #36; REQ-CORE-038 y 044 dependen de ello).
// El compose inyecta QUEUE_CONNECTION=database y SESSION_DRIVER=redis en $_SERVER, que Laravel lee antes que $_ENV.

it('REQ-CORE-038 · la suite fuerza cola sync y sesión array aunque el entorno del contenedor diga otra cosa', function () {
    expect($_SERVER['QUEUE_CONNECTION'] ?? null)->toBe('sync')
        ->and($_SERVER['SESSION_DRIVER'] ?? null)->toBe('array')
        ->and(env('QUEUE_CONNECTION'))->toBe('sync')
        ->and(env('SESSION_DRIVER'))->toBe('array');
});
