<?php

use App\Support\Organization\ForeignOrganizationRecord;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Models\FixtureBranch;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;

// Paso 0.8 · Aislamiento sobre la tabla REAL `branches` (INV-001, INV-004, INV-015). REQ-CORE-081; DEC-65 y DEC-74.
// Dos rondas: con la RLS activa (barrera primaria) y desactivada (lo único que separa A de B es el scope y el Builder).

const BI_A = OrganizationData::ORG_A;
const BI_B = OrganizationData::ORG_B;

function branchesRls(bool $enabled): void
{
    DB::connection('pgsql_owner')->statement('alter table branches '.($enabled ? 'enable' : 'disable').' row level security');
}

beforeEach(function () {
    $this->beforeApplicationDestroyed(function (): void {
        branchesRls(true);
        OrganizationData::purge();
    });
    branchesRls(true);
    OrganizationData::createPair();
    // Filas equivalentes: mismos códigos y mismo número en A y en B.
    foreach ([BI_A => 'Sede Ficticia A', BI_B => 'Sede Ficticia B'] as $organization => $name) {
        inOrganization($organization, function () use ($name): void {
            foreach (['FIC-01', 'FIC-02'] as $code) {
                FixtureBranch::query()->create(['code' => $code, 'name' => $name] + array_diff_key(CoreData::branch(), ['public_id' => 0]));
            }
        });
    }
});

it('REQ-CORE-081 · listar, buscar, actualizar y dar de baja desde A solo interviene en A; la de B es «no encontrado»', function (bool $rls) {
    $foreign = inOrganization(BI_B, fn () => FixtureBranch::query()->where('code', 'FIC-01')->firstOrFail());
    branchesRls($rls);

    inOrganization(BI_A, function () use ($foreign, $rls) {
        // No es un verde vacío: sin Eloquent, la ronda sin RLS ve las dos organizaciones.
        expect(DB::table('branches')->count())->toBe($rls ? 2 : 4);

        expect(FixtureBranch::query()->count())->toBe(2)
            ->and(FixtureBranch::query()->orderBy('code')->pluck('name')->unique()->values()->all())->toBe(['Sede Ficticia A'])
            ->and(FixtureBranch::query()->where('public_id', $foreign->public_id)->first())->toBeNull()
            ->and(FixtureBranch::query()->find($foreign->getKey()))->toBeNull()
            ->and(fn () => FixtureBranch::query()->where('public_id', $foreign->public_id)->firstOrFail())->toThrow(ModelNotFoundException::class);

        // Actualizar y dar de baja: la ajena no se toca (masivo) y una instancia ajena se rechaza.
        expect(FixtureBranch::query()->where('public_id', $foreign->public_id)->update(['name' => 'intrusa']))->toBe(0)
            ->and(FixtureBranch::query()->where('public_id', $foreign->public_id)->delete())->toBe(0)
            ->and(fn () => $foreign->update(['name' => 'intrusa']))->toThrow(ForeignOrganizationRecord::class)
            ->and(fn () => $foreign->delete())->toThrow(ForeignOrganizationRecord::class);

        expect(FixtureBranch::query()->update(['name' => 'Renombrada A']))->toBe(2);
        FixtureBranch::query()->where('code', 'FIC-01')->firstOrFail()->delete();
        expect(FixtureBranch::query()->count())->toBe(1)
            ->and(FixtureBranch::withTrashed()->count())->toBe(2);
        // El masivo sobre todo lo visible tampoco sale de A.
        expect(FixtureBranch::query()->delete())->toBe(1);
    });

    inOrganization(BI_B, fn () => expect(FixtureBranch::query()->orderBy('code')->get()->map->only(['code', 'name'])->all())->toBe([
        ['code' => 'FIC-01', 'name' => 'Sede Ficticia B'],
        ['code' => 'FIC-02', 'name' => 'Sede Ficticia B'],
    ]));
})->with(['RLS activa' => [true], 'RLS desactivada' => [false]]);

it('REQ-CORE-081 · con la RLS activa, ni el constructor crudo desde A alcanza la fila de B (sin scope)', function () {
    inOrganization(BI_A, function () {
        expect(DB::table('branches')->where('name', 'Sede Ficticia B')->count())->toBe(0)
            ->and(DB::update("update branches set name = 'intrusa' where name = 'Sede Ficticia B'"))->toBe(0);
    });
});
