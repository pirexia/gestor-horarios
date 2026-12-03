<?php

use App\Support\Queue\OrganizationQueueGuard;
use Illuminate\Config\Repository;

// Paso 0.7 · Guarda de configuración de colas (REQ-CORE-043 y REQ-CORE-011; sec B1, db H6).

/** @param array<string, mixed> $override */
function queueConfig(array $override = []): Repository
{
    return new Repository(array_replace_recursive([
        'database' => ['default' => 'pgsql'],
        'queue' => [
            'failed' => ['driver' => 'database-uuids'],
            'connections' => ['database' => ['driver' => 'database', 'connection' => null], 'sync' => ['driver' => 'sync']],
        ],
    ], $override));
}

it('REQ-CORE-043 · la aplicación no arranca con un registro de fallos que no sanea (file, dynamodb, null, database)', function (?string $driver) {
    expect(fn () => OrganizationQueueGuard::assert(queueConfig(['queue' => ['failed' => ['driver' => $driver]]])))->toThrow(RuntimeException::class)
        ->and(fn () => OrganizationQueueGuard::assert(queueConfig()))->not->toThrow(RuntimeException::class);
})->with(['file', 'dynamodb', 'null', 'database', null]);

it('REQ-CORE-011 · una conexión de cola database con otra conexión de base de datos hace fallar el arranque; null o la por defecto, no (db H6)', function () {
    expect(fn () => OrganizationQueueGuard::assert(queueConfig(['queue' => ['connections' => ['database' => ['connection' => 'pgsql_platform']]]])))->toThrow(RuntimeException::class)
        ->and(fn () => OrganizationQueueGuard::assert(queueConfig(['queue' => ['connections' => ['database' => ['connection' => 'otra']]]])))->toThrow(RuntimeException::class)
        ->and(fn () => OrganizationQueueGuard::assert(queueConfig(['queue' => ['connections' => ['database' => ['connection' => 'pgsql']]]])))->not->toThrow(RuntimeException::class);
});

it('REQ-CORE-011 · la configuración real de la aplicación cumple la guarda', function () {
    expect(fn () => OrganizationQueueGuard::assert(config()))->not->toThrow(RuntimeException::class)
        ->and(config('queue.failed.driver'))->toBe('database-uuids')
        ->and(config('queue.connections.database.connection'))->toBeNull();
});
