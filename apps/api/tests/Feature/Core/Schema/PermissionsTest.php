<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\ProbeData;

// Paso 0.8 · Catálogos `permissions`, `role_templates` y `role_template_permissions` (INV-002, INV-015).
// REQ-PERM-001 y la parte de plantillas de REQ-PERM-002 (DEC-84). Spec §5.1; DEC-55 y DEC-64.

/** Módulo ficticio creado como propietario; devuelve su id. Solo dentro de `ownerSandbox`. */
function permissionModule(): int
{
    return (int) DB::table('modules')->insertGetId(['code' => 'FIC', 'name_key' => 'modules.fic', 'phase' => 0, 'essential' => false]);
}

function permissionState(int $moduleId, string $key, string $scopes): string
{
    return CoreData::state(fn () => DB::insert(
        'insert into permissions (key, module_id, applicable_scopes) values (?, ?, ?::text[])',
        [$key, $moduleId, $scopes],
    ), 'pgsql_owner');
}

it('REQ-PERM-001 · admite una clave modulo.recurso.accion con ámbitos de los cuatro valores', function () {
    ProbeData::ownerSandbox(function () {
        $module = permissionModule();

        expect(permissionState($module, 'fic.cuadrante.ver', '{organizacion,branch,equipo,propio}'))->toBe('ok')
            ->and(permissionState($module, 'fic_2.tipo_de_turno.ver_todo', '{propio}'))->toBe('ok')
            ->and(permissionState($module, 'fic.cuadrante.ver', '{propio}'))->toBe('23505');
    });
});

it('REQ-PERM-001 · rechaza una clave que no sigue modulo.recurso.accion', function (string $key) {
    ProbeData::ownerSandbox(function () use ($key) {
        expect(permissionState(permissionModule(), $key, '{propio}'))->toBe('23514');
    });
})->with([
    'dos partes' => ['fic.ver'], 'cuatro partes' => ['fic.cuadrante.ver.todo'], 'sin puntos' => ['fic'], 'vacía' => [''],
    'mayúsculas' => ['Fic.cuadrante.ver'], 'empieza por cifra' => ['fic.1cuadrante.ver'], 'con guion' => ['fic.cuadrante.ver-todo'],
    'parte vacía' => ['fic..ver'], 'espacio final' => ['fic.cuadrante.ver '], 'comodín' => ['fic.cuadrante.*'],
]);

it('REQ-PERM-001 · rechaza unos applicable_scopes vacíos, nulos, repetidos, de varias dimensiones o fuera de los cuatro ámbitos', function (string $scopes, string $state) {
    ProbeData::ownerSandbox(function () use ($scopes, $state) {
        expect(permissionState(permissionModule(), 'fic.cuadrante.ver', $scopes))->toBe($state);
    });
})->with([
    'vacío' => ['{}', '23514'],
    'ámbito inventado' => ['{todo}', '23514'],
    'uno válido y uno inventado' => ['{propio,global}', '23514'],
    'elemento nulo' => ['{NULL}', '23514'],
    'mayúsculas' => ['{Propio}', '23514'],
    'ámbito repetido' => ['{propio,propio}', '23514'],
    'repetido entre otros' => ['{branch,propio,branch}', '23514'],
    'dos dimensiones' => ['{{branch,propio}}', '23514'],
]);

it('REQ-PERM-001 · un permiso exige un módulo existente y el módulo referenciado no se borra', function () {
    ProbeData::ownerSandbox(function () {
        $module = permissionModule();
        expect(permissionState($module + 1000, 'fic.cuadrante.ver', '{propio}'))->toBe('23503');

        permissionState($module, 'fic.cuadrante.ver', '{propio}');
        expect(CoreData::state(fn () => DB::delete('delete from modules where id = ?', [$module]), 'pgsql_owner'))->toBe('23503');
    });
});

it('REQ-PERM-001 · la concesión de una plantilla rechaza un ámbito fuera de los cuatro y un permiso repetido', function () {
    ProbeData::ownerSandbox(function () {
        permissionState(permissionModule(), 'fic.cuadrante.ver', '{propio}');
        $grant = [
            'role_template_id' => DB::table('role_templates')->where('system_key', 'empleado')->value('id'),
            'permission_id' => DB::table('permissions')->value('id'),
        ];
        $state = fn (string $scope): string => CoreData::state(fn () => DB::table('role_template_permissions')->insert($grant + ['scope' => $scope]), 'pgsql_owner');

        expect($state('todo'))->toBe('23514')
            ->and($state(''))->toBe('23514')
            ->and($state('propio'))->toBe('ok')
            ->and($state('equipo'))->toBe('23505')
            ->and(CoreData::state(fn () => DB::delete('delete from permissions'), 'pgsql_owner'))->toBe('23503')
            ->and(CoreData::state(fn () => DB::delete("delete from role_templates where system_key = 'empleado'"), 'pgsql_owner'))->toBe('23503');
    });
});

it('REQ-PERM-001 · horarios_app solo puede leer los catálogos de permisos y plantillas', function (string $table) {
    expect(DB::table($table)->count())->toBeInt()
        ->and(CoreData::state(fn () => DB::statement("insert into {$table} default values")))->toBe('42501')
        ->and(CoreData::state(fn () => DB::statement("update {$table} set updated_at = now()")))->toBe('42501')
        ->and(CoreData::state(fn () => DB::statement("delete from {$table}")))->toBe('42501')
        ->and(CoreData::state(fn () => DB::statement("truncate {$table} cascade")))->toBe('42501');
})->with(['permissions', 'role_templates', 'role_template_permissions']);

it('REQ-PERM-002 · la migración crea exactamente las 8 plantillas de rol de sistema, con su clave de traducción (DEC-84)', function () {
    $keys = ['admin_branch', 'admin_organizacion', 'auditor_dpo', 'coordinador_guardias', 'empleado', 'gestor_equipo', 'rrhh', 'visualizador'];
    $rows = DB::table('role_templates')->orderBy('system_key')->pluck('name_key', 'system_key')->all();

    expect(array_keys($rows))->toBe($keys)
        ->and(array_values($rows))->toBe(array_map(fn (string $key) => "roles.system.{$key}", $keys));
});

it('REQ-PERM-002 · una plantilla solo admite las 8 claves de sistema y no se repiten', function () {
    ProbeData::ownerSandbox(function () {
        $state = fn (string $key): string => CoreData::state(fn () => DB::table('role_templates')->insert(['system_key' => $key, 'name_key' => 'x']), 'pgsql_owner');

        expect($state('super_admin'))->toBe('23514')->and($state('empleado'))->toBe('23505');
    });
});
