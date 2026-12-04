<?php

use App\Support\Organization\ForeignOrganizationRecord;
use App\Support\Organization\OrganizationContextMissing;
use App\Support\Organization\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Tests\Fixtures\Models\ProbeChild;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Fixtures\Models\ProbeSoftParent;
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

it('REQ-CORE-002 · forceDelete masivo con orWhere no borra filas de otra organización (el de Laravel se salta applyScopes)', function () {
    inOrganization(BU_A, function () {
        ProbeChild::query()->delete();
        expect(ProbeParent::query()->where('code', 'P-9')->orWhere('code', 'P-1')->forceDelete())->toBe(1)
            ->and((new ProbeParent)->newQueryWithoutScopes()->orWhere('code', 'P-2')->forceDelete())->toBe(1)
            ->and(ProbeParent::query()->count())->toBe(1);
    });

    inOrganization(BU_B, fn () => expect(ProbeParent::query()->count())->toBe(3));
});

it('REQ-CORE-002 · forceDelete de instancia con SoftDeletes solo borra la fila propia y rechaza la de otra organización', function () {
    $own = inOrganization(BU_A, fn () => ProbeParent::query()->where('code', 'P-1')->firstOrFail()->getAttributes());
    $foreign = inOrganization(BU_B, fn () => ProbeParent::query()->where('code', 'P-1')->firstOrFail()->getAttributes());

    inOrganization(BU_A, function () use ($own, $foreign) {
        ProbeChild::query()->delete();

        $foreignModel = (new ProbeSoftParent)->newFromBuilder($foreign);
        expect(fn () => $foreignModel->forceDelete())->toThrow(ForeignOrganizationRecord::class);

        expect((new ProbeSoftParent)->newFromBuilder($own)->forceDelete())->toBeTrue()
            ->and(ProbeParent::query()->count())->toBe(2);
    });

    inOrganization(BU_B, fn () => expect(ProbeParent::query()->count())->toBe(3));
});

it('REQ-CORE-002 · exists, count, agregados, whereHas, withCount, eager loading, cursor, lazy, chunk e increment masivo solo ven A', function () {
    inOrganization(BU_A, function () {
        $unscoped = fn () => (new ProbeParent)->newQueryWithoutScopes();

        expect($unscoped()->orWhere('code', 'P-1')->exists())->toBeTrue()
            ->and($unscoped()->orWhere('code', 'P-1')->count())->toBe(1)
            ->and($unscoped()->orWhere('code', 'P-1')->orWhere('code', 'P-2')->max('visits'))->toBe(0)
            ->and($unscoped()->orWhere('code', 'P-1')->orWhere('code', 'P-2')->sum('visits'))->toBe(0)
            ->and(ProbeParent::query()->orWhere('code', 'P-1')->pluck('secret_note')->all())->toBe([ProbeData::SENTINEL_A]);

        // whereHas y withCount: las subconsultas fijan la organización de la relación al construirse.
        expect(ProbeParent::query()->whereHas('children')->count())->toBe(3)
            ->and($unscoped()->whereHas('children', fn ($q) => $q->orWhere('label', 'like', 'hijo%'))->count())->toBe(3)
            ->and(ProbeParent::query()->withCount('children')->get()->pluck('children_count')->unique()->all())->toBe([1]);

        // Eager loading.
        $parents = $unscoped()->orWhere('code', 'P-1')->with('children')->get();
        expect($parents->flatMap->children)->toHaveCount(1);

        // cursor, lazy y chunk.
        expect(iterator_to_array($unscoped()->orWhere('code', 'P-1')->cursor(), false))->toHaveCount(1)
            ->and($unscoped()->orWhere('code', 'P-1')->lazy()->count())->toBe(1);
        $seen = [];
        $unscoped()->orWhere('code', 'P-1')->orderBy('id')->chunk(2, function ($rows) use (&$seen) {
            foreach ($rows as $row) {
                $seen[] = $row->secret_note;
            }
        });
        expect($seen)->toBe([ProbeData::SENTINEL_A]);

        // increment masivo.
        expect($unscoped()->orWhere('code', 'P-1')->increment('visits', 3))->toBe(1);
    });

    inOrganization(BU_B, fn () => expect(ProbeParent::query()->sum('visits'))->toBe(0));
    inOrganization(BU_A, fn () => expect(ProbeParent::query()->sum('visits'))->toBe(3));
});

it('REQ-CORE-002 · forceDelete masivo con filas en la papelera de A y de B solo borra las de A (incluidas las de la papelera)', function () {
    // Papelera en las dos organizaciones: P-1 de A y P-1 y P-2 de B.
    inOrganization(BU_A, function () {
        ProbeChild::query()->delete();
        ProbeSoftParent::query()->where('code', 'P-1')->delete();
    });
    inOrganization(BU_B, function () {
        ProbeChild::query()->delete();
        ProbeSoftParent::query()->whereIn('code', ['P-1', 'P-2'])->delete();
        expect(ProbeSoftParent::onlyTrashed()->count())->toBe(2);
    });

    inOrganization(BU_A, function () {
        expect(ProbeSoftParent::onlyTrashed()->count())->toBe(1)
            // forceDelete no aplica el scope de papelera (como Laravel): borra la papelera propia y lo que dé el orWhere, de A solo.
            ->and(ProbeSoftParent::withTrashed()->where('code', 'P-1')->orWhere('code', 'P-3')->forceDelete())->toBe(2)
            ->and(ProbeSoftParent::withTrashed()->count())->toBe(1);
    });

    inOrganization(BU_B, function () {
        expect(ProbeSoftParent::onlyTrashed()->count())->toBe(2)
            ->and(ProbeSoftParent::withTrashed()->count())->toBe(3);
    });
});

it('REQ-CORE-002 · forceDelete sin contexto de organización lanza OrganizationContextMissing', function () {
    expect(fn () => ProbeSoftParent::query()->forceDelete())->toThrow(OrganizationContextMissing::class)
        ->and(fn () => ProbeSoftParent::withTrashed()->forceDelete())->toThrow(OrganizationContextMissing::class)
        ->and(fn () => (new ProbeParent)->newQueryWithoutScopes()->forceDelete())->toThrow(OrganizationContextMissing::class);
});
