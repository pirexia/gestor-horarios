<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeData;

// Paso 0.7 · DEC-25: `organization_id` referencia la tabla raíz con ON DELETE RESTRICT (INV-001, INV-015). Spec §6.
//
// Con transacciones reales: la organización de sonda y sus hijos están confirmados, y se intenta borrar la raíz.

beforeEach(fn () => ProbeData::seedWithModels());

it('REQ-CORE-033 · borrar una organización raíz con filas hijas falla por RESTRICT y no se pierde ninguna fila', function () {
    $delete = fn () => DB::connection('pgsql_platform')->table('probe_organizations')->where('id', ProbeData::ORG_A)->delete();

    expect($delete)->toThrow(function (QueryException $e) {
        expect($e->getCode())->toBe('23001');   // restrict_violation: la señal propia de ON DELETE RESTRICT (NO ACTION daría 23503)
    });

    expect(DB::connection('pgsql_platform')->table('probe_organizations')->where('id', ProbeData::ORG_A)->count())->toBe(1)
        ->and(ProbeData::platformRows('probe_parents', 'organization_id = '.ProbeData::ORG_A))->toHaveCount(3)
        ->and(ProbeData::platformRows('probe_children', 'organization_id = '.ProbeData::ORG_A))->toHaveCount(3);
});

it('REQ-CORE-033 · una organización sin filas hijas sí se puede borrar (la restricción es por referencia, no un bloqueo general)', function () {
    $platform = DB::connection('pgsql_platform');
    $platform->table('probe_organizations')->insert(['id' => 303, 'public_id' => ProbeData::organizationPublicId(303), 'name' => 'Organización Ficticia C']);

    expect($platform->table('probe_organizations')->where('id', 303)->delete())->toBe(1);
});
