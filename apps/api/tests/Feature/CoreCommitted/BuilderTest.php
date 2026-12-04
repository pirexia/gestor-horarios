<?php

use App\Support\Organization\OrganizationContextMissing;
use App\Support\Organization\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Tests\Fixtures\Models\ProbeChild;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Support\ProbeData;

// Paso 0.7 · El predicado de organización no se escapa con orWhere, ni en la ruta sin scope (REQ-CORE-002, REQ-CORE-003;
// ADR-002 §5, sec#1). RLS DESACTIVADA: solo el modelo base separa A de B. Un test con la RLS puesta no prueba esto.

const BU_A = ProbeData::ORG_A;
const BU_B = ProbeData::ORG_B;

beforeEach(function () {
    ProbeData::seedWithModels();
    $this->disableProbeRls();
});

/** @return list<array{string, Closure(): Builder}> */
dataset('orWhereRoutes', [
    'newQueryWithoutScopes, orWhere primero' => [fn () => (new ProbeParent)->newQueryWithoutScopes()->orWhere('code', 'P-1')],
    'newQueryWithoutScopes, where + orWhere' => [fn () => (new ProbeParent)->newQueryWithoutScopes()->where('code', 'P-2')->orWhere('code', 'P-1')],
    'withoutGlobalScopes, orWhere' => [fn () => ProbeParent::query()->withoutGlobalScopes()->orWhere('code', 'P-1')],
    'withoutGlobalScope(clase), where + orWhere' => [fn () => ProbeParent::query()->withoutGlobalScope(OrganizationScope::class)->where('code', 'P-3')->orWhere('code', 'P-1')],
    'ruta normal con scope, orWhere' => [fn () => ProbeParent::query()->where('code', 'P-2')->orWhere('code', 'P-1')],
    'newModelQuery, orWhere' => [fn () => (new ProbeParent)->newModelQuery()->orWhere('code', 'P-1')],
]);

it('REQ-CORE-002 · un orWhere del llamante no devuelve filas de otra organización en ninguna ruta de consulta', function (Closure $build) {
    $rows = inOrganization(BU_A, fn () => $build()->get());

    expect($rows->count())->toBeGreaterThanOrEqual(1)
        ->and($rows->pluck('secret_note')->unique()->values()->all())->toBe([ProbeData::SENTINEL_A]);

    // Y con B como contexto, lo contrario: la consulta es la misma, el resultado cambia con la organización.
    $rowsB = inOrganization(BU_B, fn () => $build()->get());
    expect($rowsB->pluck('secret_note')->unique()->values()->all())->toBe([ProbeData::SENTINEL_B]);
})->with('orWhereRoutes');

it('REQ-CORE-002 · el predicado va una sola vez en la ruta con scope y agrupa los wheres del llamante en la ruta sin scope', function () {
    inOrganization(BU_A, function () {
        $withScope = ProbeParent::query()->where('code', 'P-2')->orWhere('code', 'P-1')->toSql();
        $withoutScope = (new ProbeParent)->newQueryWithoutScopes()->where('code', 'P-2')->orWhere('code', 'P-1')->toSql();

        expect(substr_count($withScope, 'organization_id'))->toBe(1)
            ->and($withScope)->toBe('select * from "probe_parents" where ("code" = ? or "code" = ?) and "probe_parents"."organization_id" = ?')
            ->and($withoutScope)->toBe('select * from "probe_parents" where ("code" = ? or "code" = ?) and "probe_parents"."organization_id" = ?');
    });
});

it('REQ-CORE-002 · update y delete masivos con orWhere no tocan filas de otra organización', function () {
    inOrganization(BU_A, function () {
        ProbeChild::query()->delete();   // sin hijos que bloqueen el borrado de padres (FK)
        expect((new ProbeParent)->newQueryWithoutScopes()->where('code', 'P-9')->orWhere('code', 'P-1')->update(['visits' => 7]))->toBe(1)
            ->and(ProbeParent::query()->withoutGlobalScopes()->orWhere('code', 'P-2')->delete())->toBe(1);
    });

    inOrganization(BU_B, function () {
        expect(ProbeParent::query()->count())->toBe(3)
            ->and(ProbeParent::query()->where('code', 'P-1')->value('visits'))->toBe(0);
    });
    inOrganization(BU_A, fn () => expect(ProbeParent::query()->count())->toBe(2));
});

it('REQ-CORE-003 · las operaciones de instancia siguen funcionando con el constructor de organización', function () {
    inOrganization(BU_A, function () {
        ProbeChild::query()->delete();
        $parent = ProbeParent::query()->where('code', 'P-1')->firstOrFail();
        $parent->increment('visits');
        $parent->update(['code' => 'P-1b']);

        expect($parent->fresh()->visits)->toBe(1)
            ->and($parent->refresh()->code)->toBe('P-1b')
            ->and($parent->delete())->toBeTrue()
            ->and(ProbeParent::query()->count())->toBe(2);
    });

    inOrganization(BU_B, fn () => expect(ProbeParent::query()->where('code', 'P-1')->value('visits'))->toBe(0));
});

it('REQ-CORE-002 · sin contexto toda ruta de consulta lanza OrganizationContextMissing', function () {
    expect(fn () => (new ProbeParent)->newQueryWithoutScopes()->orWhere('code', 'P-1')->get())->toThrow(OrganizationContextMissing::class)
        ->and(fn () => ProbeParent::query()->withoutGlobalScopes()->count())->toThrow(OrganizationContextMissing::class)
        ->and(fn () => (new ProbeParent)->newModelQuery()->update(['visits' => 1]))->toThrow(OrganizationContextMissing::class);
});
