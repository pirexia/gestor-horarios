<?php

// Issue #17: los tests nunca deben usar la base de desarrollo. Dentro del contenedor, el entorno real
// trae DB_DATABASE=horarios y Laravel lo lee de $_SERVER antes que de lo que PHPUnit fuerza en $_ENV.

it('usa la base horarios_test y no la de desarrollo', function () {
    expect(config('database.connections.pgsql.database'))->toBe('horarios_test')
        ->and(config('database.default'))->toBe('pgsql');
});
