<?php

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\TestingAuditActorState;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · «No encontrado» registrado e indistinguible (INV-001, INV-002, INV-015). REQ-CORE-092; spec 0.9 §5.5,
// DEC-113; ADR-004 §9. Sin fila en audit_logs. Tabla de fixtures: audit_probe_items.

const NF_A = OrganizationData::ORG_A;

const NF_B = OrganizationData::ORG_B;

const NF_USER = 4242;

const NF_MISSING = '01k00000000000000000000009';

const NF_MALFORMED = 'no-es-un-ulid-texto-libre';

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    $this->own = inOrganization(NF_A, fn () => AuditItem::query()->create(['name' => 'Equivalente']));
    $this->foreign = inOrganization(NF_B, fn () => AuditItem::query()->create(['name' => 'Equivalente']));
    app(TestingOrganizationState::class)->set(NF_A);
    app(TestingAuditActorState::class)->set(NF_USER);
});

/** @return ArrayObject<int, array<string, mixed>> contexto de cada evento de seguridad emitido desde ahora */
function securityEvents(): ArrayObject
{
    $events = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($events): void {
        if ($event->message === 'security.resource_not_found') {
            $events->append($event->context);
        }
    });

    return $events;
}

it('REQ-CORE-092 · el ajeno, el inexistente y el mal formado responden el mismo 404, con las mismas cabeceras y sin filtrar nada', function (bool $debug, string $suffix) {
    config()->set('app.debug', $debug);
    $rows = [AuditData::rows(NF_A), AuditData::rows(NF_B)];

    $responses = array_map(
        fn (string $id) => $this->getJson("/api/_testing/audit/items/{$id}{$suffix}")->assertNotFound(),
        [$this->foreign->public_id, NF_MISSING, NF_MALFORMED],
    );

    $bodies = array_map(fn ($response) => $response->getContent(), $responses);
    $headers = array_map(
        fn ($response) => array_diff_key($response->headers->all(), ['x-request-id' => true, 'date' => true]),
        $responses,
    );

    expect($bodies[1])->toBe($bodies[0])->and($bodies[2])->toBe($bodies[0])
        ->and($headers[1])->toBe($headers[0])->and($headers[2])->toBe($headers[0])
        ->and($bodies[0])->not->toContain('AuditItem')->not->toContain($this->foreign->public_id)->not->toContain('audit_probe')
        ->and([AuditData::rows(NF_A), AuditData::rows(NF_B)])->toBe($rows);   // ninguna fila en audit_logs

    if (! $debug) {
        // El mismo cuerpo que cualquier 404 sin mensaje.
        Route::middleware('api')->get('/api/_testing/plain-404', fn () => abort(404));
        expect($this->getJson('/api/_testing/plain-404')->getContent())->toBe($bodies[0])
            ->and(json_decode($bodies[0], true))->toBe(['message' => '']);
    }
})->with(['producción' => [false], 'con depuración' => [true]])->with(['detalle' => [''], 'lectura sensible' => ['/sensitive']]);

it('REQ-CORE-092 · cada «no encontrado» emite el evento de seguridad con organización, actor y alias; el public_id solo si es un ULID', function () {
    $events = securityEvents();

    foreach ([$this->foreign->public_id, NF_MISSING, NF_MALFORMED] as $id) {
        $this->getJson("/api/_testing/audit/items/{$id}")->assertNotFound();
    }

    $base = ['event.category' => 'security.resource_not_found', 'organization_id' => NF_A, 'actor_user_id' => NF_USER, 'resource' => 'fixture_item'];
    expect($events->getArrayCopy())->toBe([
        $base + ['public_id' => $this->foreign->public_id],
        $base + ['public_id' => NF_MISSING],
        $base + ['malformed' => true],
    ]);
});

it('REQ-CORE-092 · sin usuario, el actor del evento va nulo', function () {
    app(TestingAuditActorState::class)->set(null);
    $events = securityEvents();

    $this->getJson('/api/_testing/audit/items/'.NF_MISSING)->assertNotFound();

    expect($events)->toHaveCount(1)->and($events[0])->toHaveKey('actor_user_id')->and($events[0]['actor_user_id'])->toBeNull();
});

it('REQ-CORE-092 · lo propio responde 200 y no emite nada; un borrado lógico es «no encontrado»', function () {
    $events = securityEvents();
    $this->getJson("/api/_testing/audit/items/{$this->own->public_id}")->assertOk();
    expect($events)->toHaveCount(0);

    inOrganization(NF_A, fn () => $this->own->delete());
    $this->getJson("/api/_testing/audit/items/{$this->own->public_id}")->assertNotFound();
    expect($events)->toHaveCount(1);
});

it('REQ-CORE-092 · issue #99 · un firstOrFail suelto responde el mismo 404 que el resolutor, sin la clase del modelo, y emite el evento de seguridad', function (bool $debug) {
    config()->set('app.debug', $debug);
    $events = securityEvents();

    $viaResolver = $this->getJson('/api/_testing/audit/items/'.NF_MISSING)->assertNotFound();
    $viaOrFail = $this->getJson('/api/_testing/audit/items/'.NF_MISSING.'/or-fail')->assertNotFound();
    $viaOrFailForeign = $this->getJson("/api/_testing/audit/items/{$this->foreign->public_id}/or-fail")->assertNotFound();

    // Con depuración la traza (fichero y línea del lanzamiento) difiere por construcción: solo se compara en producción.
    if (! $debug) {
        $headers = fn ($response) => array_diff_key($response->headers->all(), ['x-request-id' => true, 'date' => true]);
        expect($viaOrFail->getContent())->toBe($viaResolver->getContent())->and($viaOrFailForeign->getContent())->toBe($viaResolver->getContent())
            ->and($headers($viaOrFail))->toBe($headers($viaResolver))->and($headers($viaOrFailForeign))->toBe($headers($viaResolver))
            ->and($viaOrFail->getContent())->not->toContain('AuditItem')->not->toContain('No query results')->not->toContain($this->foreign->public_id);
    }
    expect($viaOrFail->getContent())->not->toContain('No query results');

    $base = ['event.category' => 'security.resource_not_found', 'organization_id' => NF_A, 'actor_user_id' => NF_USER];
    expect($events->getArrayCopy())->toBe([
        $base + ['resource' => 'fixture_item', 'public_id' => NF_MISSING],
        $base + ['resource' => 'fixture_item', 'via' => 'model_not_found'],
        $base + ['resource' => 'fixture_item', 'via' => 'model_not_found'],
    ]);   // sin public_id en el de la red de seguridad: no es fiable
})->with(['producción' => [false], 'con depuración' => [true]]);

it('REQ-CORE-092 · issue #99 · la vinculación implícita de un modelo de organización está prohibida: falla en cerrado y sin datos', function () {
    $this->withoutExceptionHandling();
    $item = new AuditItem;

    expect($item->getRouteKeyName())->toBe('public_id')
        ->and(fn () => $item->resolveRouteBinding($this->own->public_id))->toThrow(LogicException::class)
        ->and(fn () => $item->resolveRouteBinding($this->own->public_id, 'public_id'))->toThrow(LogicException::class)
        ->and(fn () => $item->resolveChildRouteBinding('lines', 'x', null))->toThrow(LogicException::class)
        ->and(fn () => $this->getJson("/api/_testing/audit/bound/{$this->own->public_id}"))->toThrow(LogicException::class);
});

it('REQ-CORE-092 · issue #99 · las sondas del 0.7 con firstOrFail dan el mismo 404 que el resolutor', function (string $url) {
    config()->set('app.debug', false);
    $events = securityEvents();

    $body = $this->getJson($url)->assertNotFound()->getContent();

    expect(json_decode($body, true))->toBe(['message' => ''])->and($events)->toHaveCount(1)->and($events[0])->toMatchArray(['via' => 'model_not_found', 'organization_id' => NF_A]);
})->with(['probe-parents' => ['/api/_testing/probe-parents/'.NF_MISSING], 'branches' => ['/api/_testing/branches/'.NF_MISSING]]);
