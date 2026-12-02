<?php

use App\Support\Organization\ForeignOrganizationRecord;
use App\Support\Organization\OrganizationContextMissing;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Support\ProbeData;

// Paso 0.7 · Operaciones sobre INSTANCIA cargada en otra organización (INV-001, INV-015; sec#1). Spec §11.2.
//
// Con RLS DESACTIVADA: solo el modelo base separa A de B. `save`, `update`, `delete`, `increment`, `fresh`, `refresh` y
// `lockForUpdate` no pasan por el scope global; los cubren los eventos `updating`/`deleting` y el predicado de
// organización de `newModelQuery()`.

const IN_A = ProbeData::ORG_A;
const IN_B = ProbeData::ORG_B;

beforeEach(function () {
    ProbeData::seedWithModels();
    $this->disableProbeRls();
});

/** Una instancia de A cargada dentro de A y llevada fuera de su contexto. */
function parentOfA(): ProbeParent
{
    return inOrganization(IN_A, fn () => ProbeParent::query()->where('code', 'P-1')->firstOrFail());
}

/** La fila de A tal como está en la base (con `horarios_platform`, fuera del scope). */
function storedParentOfA(): object
{
    return ProbeData::platformRows('probe_parents', 'organization_id = '.IN_A." and code = 'P-1'")[0] ?? (object) [];
}

it('REQ-CORE-024 · save, update, delete e increment de una instancia de A dentro de B lanzan el error tipado y la fila de A no cambia', function (string $operation) {
    $parent = parentOfA();
    $before = storedParentOfA();

    $run = fn () => inOrganization(IN_B, function () use ($parent, $operation) {
        match ($operation) {
            'save' => tap($parent, fn ($p) => $p->code = 'HACKEADO')->save(),
            'update' => $parent->update(['code' => 'HACKEADO']),
            'delete' => $parent->delete(),
            'increment' => $parent->increment('visits'),
        };
    });

    expect($run)->toThrow(ForeignOrganizationRecord::class);

    $after = storedParentOfA();
    expect($after->code)->toBe($before->code)->and($after->visits)->toBe($before->visits);
    expect(ProbeData::platformRows('probe_parents', 'organization_id = '.IN_A))->toHaveCount(3);
})->with(['save', 'update', 'delete', 'increment']);

it('REQ-CORE-001 · save, update, delete, increment y refresh de una instancia sin organización en curso fallan en cerrado', function (string $operation) {
    $parent = parentOfA();

    $run = fn () => match ($operation) {
        'save' => tap($parent, fn ($p) => $p->code = 'X')->save(),
        'update' => $parent->update(['code' => 'X']),
        'delete' => $parent->delete(),
        'increment' => $parent->increment('visits'),
        'refresh' => $parent->refresh(),
        'fresh' => $parent->fresh(),
    };

    expect($run)->toThrow(OrganizationContextMissing::class);
    expect(storedParentOfA()->code)->toBe('P-1');
})->with(['save', 'update', 'delete', 'increment', 'refresh', 'fresh']);

it('REQ-CORE-022 · refresh, fresh y lockForUpdate de una instancia de A dentro de B dan «no encontrado» y no leen la fila', function () {
    $parent = parentOfA();

    inOrganization(IN_B, function () use ($parent) {
        expect(fn () => $parent->refresh())->toThrow(ModelNotFoundException::class)
            ->and($parent->fresh())->toBeNull()
            ->and(ProbeParent::query()->lockForUpdate()->find($parent->id))->toBeNull()
            ->and($parent->newQuery()->lockForUpdate()->find($parent->id))->toBeNull()
            ->and($parent->newQueryWithoutScopes()->find($parent->id))->toBeNull()
            ->and($parent->newQueryWithoutRelationships()->find($parent->id))->toBeNull()
            ->and($parent->newModelQuery()->find($parent->id))->toBeNull();
    });
});

it('REQ-CORE-002 · control positivo: las mismas operaciones sobre una instancia de A dentro de A funcionan', function () {
    inOrganization(IN_A, function () {
        $parent = ProbeParent::query()->where('code', 'P-1')->firstOrFail();

        $parent->update(['code' => 'P-1-bis']);
        $parent->increment('visits');
        $parent->refresh();

        expect($parent->code)->toBe('P-1-bis')->and($parent->visits)->toBe(1)
            ->and($parent->fresh()->code)->toBe('P-1-bis')
            ->and(ProbeParent::query()->lockForUpdate()->find($parent->id)?->code)->toBe('P-1-bis');

        $parent->children()->delete();
        $parent->delete();
        expect(ProbeParent::query()->where('code', 'P-1-bis')->exists())->toBeFalse();
    });
});

it('REQ-CORE-002 · el identificador interno y la organización no se serializan nunca: ni toArray ni JSON', function () {
    inOrganization(IN_A, function () {
        $parent = ProbeParent::query()->firstOrFail();
        $parent->setRelation('children', $parent->children()->get());

        expect($parent->toArray())->not->toHaveKeys(['id', 'organization_id'])
            ->and($parent->toJson())->not->toContain('organization_id')->not->toContain('"id"')
            ->and($parent->children->first()->toArray())->not->toHaveKeys(['id', 'organization_id']);
    });
});
