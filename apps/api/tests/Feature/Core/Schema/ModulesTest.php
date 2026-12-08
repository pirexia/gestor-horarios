<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\ProbeData;

// Paso 0.8 · Catálogo compartido `modules` (INV-015). REQ-CORE-075. Spec §5.1; DEC-55.
// La aplicación no escribe catálogos: las filas las crea horarios_owner en una transacción que se revierte.

/** @param  array<string, mixed>  $overrides */
function moduleRow(array $overrides = []): array
{
    return $overrides + ['code' => 'CORE', 'name_key' => 'modules.core', 'phase' => 0, 'essential' => true];
}

it('REQ-CORE-075 · admite los códigos del §6 y deja depends_on vacío por defecto', function (string $code) {
    ProbeData::ownerSandbox(function () use ($code) {
        expect(CoreData::state(fn () => DB::table('modules')->insert(moduleRow(['code' => $code])), 'pgsql_owner'))->toBe('ok');

        $row = DB::selectOne('select depends_on::text as depends_on, created_at, updated_at from modules where code = ?', [$code]);
        expect($row->depends_on)->toBe('{}')->and($row->created_at)->not->toBeNull()->and($row->updated_at)->not->toBeNull();
    });
})->with(['CORE', 'BO', 'ONCALL', 'ABCDEFGH']);

it('REQ-CORE-075 · rechaza un código que no sigue el formato del §6', function (string $code) {
    ProbeData::ownerSandbox(function () use ($code) {
        expect(CoreData::state(fn () => DB::table('modules')->insert(moduleRow(['code' => $code])), 'pgsql_owner'))->toBe('23514');
    });
})->with(['vacío' => [''], 'una letra' => ['A'], 'nueve letras' => ['ABCDEFGHI'], 'minúsculas' => ['core'], 'con cifra' => ['CORE1'], 'con guion' => ['ON-CALL'], 'con espacio' => ['CORE ']]);

it('REQ-CORE-075 · rechaza un código repetido', function () {
    ProbeData::ownerSandbox(function () {
        DB::table('modules')->insert(moduleRow());

        expect(CoreData::state(fn () => DB::table('modules')->insert(moduleRow()), 'pgsql_owner'))->toBe('23505');
    });
});

it('REQ-CORE-075 · horarios_app solo puede leer el catálogo', function (string $sql) {
    expect(DB::table('modules')->count())->toBeInt()
        ->and(CoreData::state(fn () => DB::statement($sql)))->toBe('42501');
})->with([
    'insert' => ["insert into modules (code, name_key, phase, essential) values ('CORE', 'modules.core', 0, true)"],
    'update' => ["update modules set name_key = 'x'"],
    'delete' => ['delete from modules'],
    'truncate' => ['truncate modules cascade'],
]);

it('REQ-CORE-075 · horarios_platform y horarios_resolver no leen el catálogo', function (string $connection) {
    expect(CoreData::state(fn () => DB::connection($connection)->select('select count(*) from modules'), $connection))->toBe('42501');
})->with(['pgsql_platform', 'pgsql_resolver']);
