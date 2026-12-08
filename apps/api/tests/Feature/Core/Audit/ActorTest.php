<?php

use App\Http\Middleware\ResolveOrganization;
use App\Support\Audit\AuditExecution;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Console\AuditProbeCommand;
use Tests\Fixtures\Http\TestingAuditActorState;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.9 · INV-003 · Actor, origen y correlación en HTTP y consola (INV-015). REQ-CORE-089; spec 0.9 DEC-101 y 102;
// ADR-004 §6. La cola, en CoreCommitted/Audit/QueuedActorTest. Tabla de fixtures: audit_probe_items.

const AC_A = OrganizationData::ORG_A;

const AC_ULID = '/^[0-7][0-9a-hjkmnp-tv-z]{25}$/';

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    app(TestingOrganizationState::class)->set(AC_A);

    Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class])->post('/audit-items', function () {
        $item = AuditItem::query()->create(['name' => 'Creado por HTTP']);
        $item->update(['name' => 'Modificado por HTTP']);

        return response()->json(['data' => ['id' => $item->public_id]], 201);
    });
});

it('REQ-CORE-089 · INV-003 · una petición autenticada deja su usuario como actor, origen http y el request_id que devuelve la respuesta', function () {
    app(TestingAuditActorState::class)->set(4242);

    $response = $this->postJson('/api/_testing/audit-items')->assertCreated();

    $rows = AuditData::rows(AC_A);
    $requestId = $response->headers->get('X-Request-Id');

    expect($requestId)->toMatch(AC_ULID)->and($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect($row)->toMatchArray([
            'actor_type' => 'usuario', 'actor_user_id' => 4242, 'request_id' => $requestId, 'context' => ['origin' => 'http'],
        ]);
    }
});

it('REQ-CORE-089 · sin usuario el actor es sistema, y cada petición tiene su propio request_id', function () {
    $first = $this->postJson('/api/_testing/audit-items')->headers->get('X-Request-Id');
    $second = $this->postJson('/api/_testing/audit-items')->headers->get('X-Request-Id');

    expect($first)->not->toBe($second)
        ->and(array_unique(array_column(AuditData::rows(AC_A), 'actor_type')))->toBe(['sistema'])
        ->and(array_values(array_unique(array_column(AuditData::rows(AC_A), 'request_id'))))->toBe([$first, $second]);
});

it('REQ-CORE-089 · el X-Request-Id y el usuario que mande el cliente se ignoran', function () {
    $response = $this->postJson('/api/_testing/audit-items', ['actor_user_id' => 7], ['X-Request-Id' => '01k00000000000000000000001', 'X-User-Id' => '7']);

    expect($response->headers->get('X-Request-Id'))->not->toBe('01k00000000000000000000001')->toMatch(AC_ULID)
        ->and(AuditData::last(AC_A))->toMatchArray(['actor_type' => 'sistema', 'actor_user_id' => null, 'request_id' => $response->headers->get('X-Request-Id')]);
});

it('REQ-CORE-089 · también las respuestas 401 y 404 llevan X-Request-Id', function () {
    $this->getJson('/api/no-existe')->assertNotFound()->assertHeader('X-Request-Id');

    app(TestingOrganizationState::class)->set(null);
    $this->postJson('/api/_testing/audit-items')->assertUnauthorized()->assertHeader('X-Request-Id');
});

it('REQ-CORE-089 · al terminar la petición no queda su ejecución: lo siguiente es consola y sistema', function () {
    app(TestingAuditActorState::class)->set(4242);
    $requestId = $this->postJson('/api/_testing/audit-items')->headers->get('X-Request-Id');

    inOrganization(AC_A, fn () => AuditItem::query()->create(['name' => 'Fuera de la petición']));

    expect(AuditData::last(AC_A))->toMatchArray(['actor_type' => 'sistema', 'context' => ['origin' => 'console']])
        ->and(AuditData::last(AC_A)['request_id'])->not->toBe($requestId);
});

it('REQ-CORE-089 · un comando de consola deja actor sistema, origen console, su nombre y un request_id por ejecución', function () {
    // En los tests Laravel no reenvía CommandStarting y CommandFinished; en `php artisan` sí (ver RunsQueueWorker).
    $kernel = app(Kernel::class);
    $kernel->rerouteSymfonyCommandEvents();
    (new ReflectionProperty($kernel, 'artisan'))->setValue($kernel, null);
    Artisan::registerCommand(new AuditProbeCommand);
    ProbeData::seedOrganizations();
    $publicId = ProbeData::organizationPublicId(AC_A);
    app(TestingAuditActorState::class)->set(4242);

    expect(Artisan::call('probe:audit', ['--organization' => $publicId]))->toBe(0)
        ->and(Artisan::call('probe:audit', ['--organization' => $publicId]))->toBe(0);

    $rows = AuditData::rows(AC_A);
    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['actor_type' => 'sistema', 'actor_user_id' => null, 'context' => ['command' => 'probe:audit', 'origin' => 'console']])
        ->and($rows[0]['request_id'])->toMatch(AC_ULID)->not->toBe($rows[1]['request_id'])
        ->and(app(AuditExecution::class)->command())->toBeNull();
});
