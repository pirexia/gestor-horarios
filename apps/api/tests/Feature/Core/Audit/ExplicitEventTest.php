<?php

use App\Support\Audit\AuditRecorder;
use App\Support\Audit\InvalidAuditData;
use App\Support\Organization\ForeignOrganizationRecord;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · INV-003 · Eventos de negocio explícitos y su lista cerrada de `context` (INV-015). REQ-CORE-090 y 086; spec
// 0.9 §5.2, DEC-95 a 97; ADR-004 §7. Tabla de fixtures: audit_probe_items.

const EE_A = OrganizationData::ORG_A;
const EE_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    $this->item = inOrganization(EE_A, fn () => AuditItem::query()->create(['name' => 'Elemento Ficticio']));
});

/** @param  array<array-key, mixed>  $changes  @param  array<array-key, mixed>  $context */
function recordOn(AuditItem $item, array $changes = [], array $context = [], string $event = 'fixture.published'): void
{
    inOrganization(EE_A, fn () => app(AuditRecorder::class)->record($item, $event, $changes, $context));
}

it('REQ-CORE-090 · INV-003 · un evento registrado deja una fila con su código, sus claves de context y los changes según la política', function () {
    recordOn($this->item, [
        'name' => ['before' => 'a', 'after' => 'b'],
        'note' => ['before' => 'privado', 'after' => 'privado'],
        'api_token' => ['after' => 'secreto'],
        'fic.cuadrante.ver' => ['after' => 'organizacion'],
    ], ['purpose' => 'fixture', 'count' => 3, 'draft' => false, 'batch' => '01k00000000000000000000101']);

    expect(AuditData::last(EE_A))->toMatchArray([
        'event' => 'fixture.published', 'auditable_type' => 'fixture_item', 'auditable_id' => $this->item->getKey(),
        'context' => ['batch' => '01k00000000000000000000101', 'count' => 3, 'draft' => false, 'origin' => 'console', 'purpose' => 'fixture'],
    ])->and(AuditData::last(EE_A)['changes'])->toEqual([
        'name' => ['before' => 'a', 'after' => 'b'],
        'note' => ['changed' => true],
        'api_token' => ['changed' => true],
        'fic.cuadrante.ver' => ['after' => 'organizacion'],
    ]);
});

it('REQ-CORE-090 · REQ-CORE-086 · un código fuera del registro, una clave de context no declarada, texto libre o una forma de changes inventada lanzan y no escriben', function (array $changes, array $context, string $event) {
    expect(fn () => recordOn($this->item, $changes, $context, $event))->toThrow(InvalidAuditData::class)
        ->and(AuditData::events(EE_A))->toBe(['created']);
})->with([
    'código fuera del registro' => [[], [], 'fixture.unknown'],
    'clave no declarada' => [[], ['reason' => 'x'], 'fixture.published'],
    'texto libre en context' => [[], ['purpose' => 'Revisión de María'], 'fixture.published'],
    'código demasiado largo' => [[], ['purpose' => str_repeat('a', 65)], 'fixture.published'],
    'entero como texto' => [[], ['count' => '3'], 'fixture.published'],
    'booleano como entero' => [[], ['draft' => 1], 'fixture.published'],
    'ULID mal formado' => [[], ['batch' => 'no-es-ulid'], 'fixture.published'],
    'origin del llamante' => [[], ['origin' => 'http'], 'fixture.published'],
    'texto libre en una clave que no es columna' => [['detalle' => ['after' => 'Texto libre']], [], 'fixture.published'],
    'clave de changes con texto' => [['Motivo de baja' => ['after' => 'x']], [], 'fixture.published'],
    'changes sin antes ni después' => [['name' => ['valor' => 'x']], [], 'fixture.published'],
    'changed falso' => [['name' => ['changed' => false]], [], 'fixture.published'],
    'columna con valor: texto más largo que el tope' => [['name' => ['after' => str_repeat('a', 256)]], [], 'fixture.published'],
    'columna con valor: un array' => [['name' => ['after' => ['a' => 1]]], [], 'fixture.published'],
    'columna con valor: un objeto' => [['quantity' => ['after' => new stdClass]], [], 'fixture.published'],
]);

it('REQ-CORE-090 · la variante sin modelo registra por tabla e identificador con el alias de la tabla (ADR-004 §7)', function () {
    inOrganization(EE_A, fn () => app(AuditRecorder::class)->recordExplicit('roles', 42, 'fixture.published', ['fic.cuadrante.ver' => ['after' => 'branch']]));

    expect(AuditData::last(EE_A))->toMatchArray(['auditable_type' => 'role', 'auditable_id' => 42, 'event' => 'fixture.published']);

    expect(fn () => inOrganization(EE_A, fn () => app(AuditRecorder::class)->recordExplicit('tabla_sin_alias', 1, 'fixture.published')))
        ->toThrow(InvalidAuditData::class);
});

it('REQ-CORE-090 · una columna con política valor admite escalares y texto de hasta el tope', function () {
    recordOn($this->item, ['name' => ['before' => str_repeat('a', 255), 'after' => null], 'quantity' => ['after' => 3], 'status' => ['after' => true]]);

    expect(AuditData::last(EE_A)['changes'])->toHaveKeys(['name', 'quantity', 'status']);
});

it('REQ-CORE-090 · REQ-CORE-091 · el evento read no se admite como explícito, ni con modelo ni por tabla', function () {
    expect(fn () => inOrganization(EE_A, fn () => app(AuditRecorder::class)->recordExplicit('audit_probe_items', (int) $this->item->getKey(), 'read')))
        ->toThrow(InvalidAuditData::class)
        ->and(fn () => recordOn($this->item, [], [], 'read'))->toThrow(InvalidAuditData::class)
        ->and(AuditData::events(EE_A))->toBe(['created']);
});

it('REQ-CORE-090 · INV-001 · no se registra sobre un modelo sin guardar ni sobre uno de otra organización', function () {
    expect(fn () => recordOn(new AuditItem))->toThrow(InvalidAuditData::class)
        ->and(fn () => inOrganization(EE_B, fn () => app(AuditRecorder::class)->record($this->item, 'fixture.published')))
        ->toThrow(ForeignOrganizationRecord::class)
        ->and(AuditData::rows(EE_B))->toBe([]);
});
