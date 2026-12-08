<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.8 · Tabla real `roles` y disparador de roles de sistema (INV-001, INV-002, INV-004, INV-015). REQ-PERM-002
// (esquema y disparador; la sincronización es del tramo 3), REQ-CORE-061, 071 y 074. Spec §5.1 y §9.5; DEC-72, 79, 84 y 90.
// `23000` es el código propio del disparador de roles de sistema.

const RO_A = OrganizationData::ORG_A;
const RO_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(function () {
        OrganizationData::purge();
        CoreData::purgePermissions();
    });
    OrganizationData::createPair();
    $this->permission = CoreData::permission();
    $this->otherPermission = CoreData::permission('fic.cuadrante.editar');
    $this->system = CoreData::seed('roles', RO_A, CoreData::systemRole('empleado'));
    $this->custom = CoreData::seed('roles', RO_A, CoreData::role());
    $this->systemGrant = CoreData::seed('role_permissions', RO_A, ['role_id' => $this->system, 'permission_id' => $this->permission, 'scope' => 'propio']);
    $this->customGrant = CoreData::seed('role_permissions', RO_A, ['role_id' => $this->custom, 'permission_id' => $this->permission, 'scope' => 'propio']);
});

/**
 * Cada escritura prohibida sobre un rol de sistema o sus concesiones (DEC-79), como [nombre => operación].
 *
 * @return array<string, Closure(): mixed>
 */
function systemRoleWrites(object $test, ?string $connection = null): array
{
    $roles = fn () => DB::connection($connection)->table('roles');
    $grants = fn () => DB::connection($connection)->table('role_permissions');
    $organization = ['organization_id' => RO_A];

    return [
        'inserta un rol de sistema' => fn () => $roles()->insert($organization + CoreData::systemRole('rrhh')),
        'actualiza un rol de sistema' => fn () => $roles()->where('id', $test->system)->update(['updated_at' => '2026-12-08 10:00:00+00']),
        'da de baja un rol de sistema' => fn () => $roles()->where('id', $test->system)->update(['deleted_at' => '2026-12-08 10:00:00+00']),
        'convierte un rol de sistema en propio' => fn () => $roles()->where('id', $test->system)->update(['system_key' => null, 'name_key' => null, 'name' => 'Mío']),
        'convierte un rol propio en rol de sistema' => fn () => $roles()->where('id', $test->custom)->update(['system_key' => 'rrhh', 'name_key' => 'roles.system.rrhh', 'name' => null]),
        'borra un rol de sistema' => fn () => $roles()->where('id', $test->system)->delete(),
        'inserta una concesión en un rol de sistema' => fn () => $grants()->insert($organization + ['role_id' => $test->system, 'permission_id' => $test->otherPermission, 'scope' => 'propio']),
        'actualiza una concesión de un rol de sistema' => fn () => $grants()->where('id', $test->systemGrant)->update(['scope' => 'organizacion']),
        'borra una concesión de un rol de sistema' => fn () => $grants()->where('id', $test->systemGrant)->delete(),
        // La concesión de destino no colisiona: se mueve cambiando también el permiso.
        'mueve una concesión propia a un rol de sistema' => fn () => $grants()->where('id', $test->customGrant)->update(['role_id' => $test->system, 'permission_id' => $test->otherPermission]),
        'saca una concesión de un rol de sistema' => fn () => $grants()->where('id', $test->systemGrant)->update(['role_id' => $test->custom, 'permission_id' => $test->otherPermission]),
    ];
}

it('REQ-PERM-002 · horarios_app no crea, edita, borra ni fabrica roles de sistema ni toca sus concesiones: lo rechaza el disparador (DEC-79)', function () {
    // `DELETE` sobre `roles` se concede solo aquí, para que lo que rechace sea el disparador y no la falta de privilegio.
    CoreData::withGrants([['horarios_app', 'roles', 'delete']], function () {
        inOrganization(RO_A, function () {
            foreach (systemRoleWrites($this) as $name => $write) {
                expect(CoreData::state($write))->toBe('23000', $name);
            }
        });
    });
});

it('REQ-PERM-002 · horarios_platform, aun con privilegios, tampoco puede: el disparador solo exime a horarios_owner', function () {
    // La plataforma no tiene nada sobre estas tablas (REQ-CORE-061): se le concede aquí para llegar hasta el disparador.
    CoreData::withGrants([
        ['horarios_platform', 'roles', 'select, insert, update, delete'],
        ['horarios_platform', 'role_permissions', 'select, insert, update, delete'],
        ['horarios_platform', 'roles_id_seq', 'usage'],
        ['horarios_platform', 'role_permissions_id_seq', 'usage'],
    ], function () {
        foreach (systemRoleWrites($this, 'pgsql_platform') as $name => $write) {
            expect(CoreData::state($write, 'pgsql_platform'))->toBe('23000', $name);
        }
    });
});

it('REQ-PERM-002 · horarios_owner sí hace cada una de esas operaciones con el contexto de la organización (DEC-79)', function () {
    // La baja lógica no está entre ellas: un rol de sistema no se da de baja ni por el propietario (CHECK, test aparte).
    $names = array_diff(array_keys(systemRoleWrites($this, 'pgsql_owner')), ['da de baja un rol de sistema']);

    foreach ($names as $name) {
        ProbeData::ownerSandbox(function () use ($name) {
            ProbeData::context(RO_A, 'pgsql_owner');
            // El borrado de un rol de sistema exige quitar antes sus concesiones (FK).
            if ($name === 'borra un rol de sistema') {
                DB::table('role_permissions')->where('role_id', $this->system)->delete();
            }

            expect(CoreData::state(systemRoleWrites($this, 'pgsql_owner')[$name], 'pgsql_owner'))->toBe('ok', $name);
        });
    }
});

it('REQ-PERM-002 · los roles propios y sus concesiones siguen editables por horarios_app', function () {
    inOrganization(RO_A, function () {
        $role = DB::table('roles')->insertGetId(CoreData::role(['name' => 'Otro rol']));
        expect(DB::table('roles')->where('id', $role)->update(['name' => 'Renombrado', 'updated_at' => '2026-12-08 10:00:00+00']))->toBe(1)
            ->and(DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $this->permission, 'scope' => 'propio']))->toBeTrue()
            ->and(DB::table('role_permissions')->where('role_id', $role)->update(['scope' => 'branch']))->toBe(1)
            // Mover una concesión entre dos roles propios es legítimo.
            ->and(DB::table('role_permissions')->where('role_id', $role)->update(['role_id' => $this->custom, 'permission_id' => $this->otherPermission]))->toBe(1)
            ->and(DB::table('role_permissions')->where('role_id', $this->custom)->delete())->toBe(2)
            ->and(DB::table('roles')->where('id', $role)->update(['deleted_at' => '2026-12-08 10:00:00+00']))->toBe(1);
    });
});

it('REQ-PERM-002 · una concesión que apunta a un rol no visible (de otra organización o inexistente) se rechaza en cerrado', function () {
    $foreign = CoreData::seed('roles', RO_B, CoreData::role());

    inOrganization(RO_A, function () use ($foreign) {
        foreach ([$foreign, $foreign + 1000] as $role) {
            expect(CoreData::state(fn () => DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $this->permission, 'scope' => 'propio'])))->toBe('23000')
                ->and(CoreData::state(fn () => DB::table('role_permissions')->where('id', $this->customGrant)->update(['role_id' => $role])))->toBe('23000');
        }
    });
});

it('REQ-PERM-002 · la FK compuesta impide una concesión a un rol de otra organización incluso a horarios_owner', function () {
    $foreign = CoreData::seed('roles', RO_B, CoreData::role());

    ProbeData::ownerSandbox(function () use ($foreign) {
        ProbeData::context(RO_A, 'pgsql_owner');

        expect(CoreData::state(fn () => DB::table('role_permissions')->insert(['role_id' => $foreign, 'permission_id' => $this->permission, 'scope' => 'propio']), 'pgsql_owner'))->toBe('23503');
    });
});

it('REQ-PERM-002 · el disparador bloquea la fila del rol: una concesión espera a quien lo está cambiando', function () {
    DB::connection('pgsql_owner')->transaction(function () {
        ProbeData::context(RO_A, 'pgsql_owner');
        // `FOR NO KEY UPDATE` choca con el `FOR SHARE` del disparador, pero no con el bloqueo de la FK.
        DB::connection('pgsql_owner')->select('select 1 from roles where id = ? for no key update', [$this->custom]);

        inOrganization(RO_A, function () {
            expect(CoreData::state(function () {
                DB::statement("set local lock_timeout = '200ms'");
                DB::table('role_permissions')->insert(['role_id' => $this->custom, 'permission_id' => $this->otherPermission, 'scope' => 'propio']);
            }))->toBe('55P03');
        });
    });
});

it('REQ-PERM-002 · una organización tiene como mucho un rol por clave de sistema', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::context(RO_A, 'pgsql_owner');
        expect(CoreData::state(fn () => DB::table('roles')->insert(CoreData::systemRole('empleado')), 'pgsql_owner'))->toBe('23505')
            ->and(CoreData::state(fn () => DB::table('roles')->insert(CoreData::systemRole('rrhh')), 'pgsql_owner'))->toBe('ok');

        ProbeData::context(RO_B, 'pgsql_owner');
        expect(CoreData::state(fn () => DB::table('roles')->insert(CoreData::systemRole('empleado')), 'pgsql_owner'))->toBe('ok');
    });
});

it('REQ-PERM-002 · un rol de sistema no se marca como borrado, ni siquiera por horarios_owner', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::context(RO_A, 'pgsql_owner');

        expect(CoreData::state(fn () => DB::table('roles')->where('id', $this->system)->update(['deleted_at' => '2026-12-08 10:00:00+00']), 'pgsql_owner'))->toBe('23514');
    });
});

it('REQ-PERM-002 · un rol tiene clave de sistema y de traducción, o nombre propio: nunca ambas cosas ni ninguna', function (array $columns) {
    ProbeData::ownerSandbox(function () use ($columns) {
        ProbeData::context(RO_A, 'pgsql_owner');

        expect(CoreData::state(fn () => DB::table('roles')->insert(['public_id' => CoreData::publicId()] + $columns), 'pgsql_owner'))->toBe('23514');
    });
})->with([
    'ninguna' => [[]],
    'sistema sin traducción' => [['system_key' => 'rrhh']],
    'traducción sin sistema' => [['name_key' => 'roles.system.rrhh']],
    'sistema con nombre' => [['system_key' => 'rrhh', 'name_key' => 'roles.system.rrhh', 'name' => 'Mío']],
    'nombre y traducción' => [['name_key' => 'roles.system.rrhh', 'name' => 'Mío']],
    'clave de sistema inventada' => [['system_key' => 'super_admin', 'name_key' => 'x']],
]);

it('REQ-PERM-002 · system_key solo admite claves que existan en role_templates (DEC-84)', function () {
    ProbeData::ownerSandbox(function () {
        DB::table('role_templates')->where('system_key', 'visualizador')->delete();
        ProbeData::context(RO_A, 'pgsql_owner');

        expect(CoreData::state(fn () => DB::table('roles')->insert(CoreData::systemRole('visualizador')), 'pgsql_owner'))->toBe('23503');
    });
});

it('REQ-PERM-002 · dos roles propios vigentes no comparten nombre; el de uno dado de baja se reutiliza (DEC-90)', function () {
    inOrganization(RO_A, function () {
        $insert = fn (): string => CoreData::state(fn () => DB::table('roles')->insert(CoreData::role()));

        expect($insert())->toBe('23505')
            ->and(DB::table('roles')->where('id', $this->custom)->update(['deleted_at' => '2026-12-08 10:00:00+00']))->toBe(1)
            ->and($insert())->toBe('ok')
            ->and($insert())->toBe('23505');
    });
    inOrganization(RO_B, fn () => expect(CoreData::state(fn () => DB::table('roles')->insert(CoreData::role())))->toBe('ok'));
});

it('REQ-CORE-071 · horarios_app no borra roles, ni con SQL nativo: la baja es lógica', function () {
    expect(DB::selectOne("select has_table_privilege('horarios_app', 'roles', 'DELETE') as ok")->ok)->toBeFalse();

    inOrganization(RO_A, function () {
        expect(CoreData::state(fn () => DB::delete('delete from roles where id = ?', [$this->custom])))->toBe('42501')
            ->and(CoreData::state(fn () => DB::statement('truncate roles cascade')))->toBe('42501')
            ->and(DB::table('roles')->where('id', $this->custom)->update(['deleted_at' => '2026-12-08 10:00:00+00']))->toBe(1);
    });
});

it('REQ-CORE-061 · horarios_app no cambia id, public_id, organization_id ni created_at de un rol o de una concesión', function () {
    inOrganization(RO_A, function () {
        $values = ['id' => '999999', 'organization_id' => (string) RO_B, 'created_at' => '2020-01-01 00:00:00+00'];
        foreach ($values + ['public_id' => '01m99999999999999999999999'] as $column => $value) {
            expect(CoreData::state(fn () => DB::table('roles')->where('id', $this->custom)->update([$column => $value])))->toBe('42501', "roles.{$column}");
        }
        foreach ($values as $column => $value) {
            expect(CoreData::state(fn () => DB::table('role_permissions')->where('id', $this->customGrant)->update([$column => $value])))->toBe('42501', "role_permissions.{$column}");
        }
    });
});

it('REQ-CORE-061 · cada organización solo ve y cambia sus roles y concesiones; plataforma y resolutor no tienen acceso', function () {
    inOrganization(RO_B, fn () => expect(DB::table('roles')->count())->toBe(0)
        ->and(DB::table('role_permissions')->count())->toBe(0)
        ->and(DB::table('roles')->update(['name' => 'Ajeno']))->toBe(0)
        ->and(DB::table('role_permissions')->delete())->toBe(0));
    expect(DB::table('roles')->count())->toBe(0)->and(DB::table('role_permissions')->count())->toBe(0);   // sin contexto

    foreach (['pgsql_platform', 'pgsql_resolver'] as $connection) {
        foreach (['roles', 'role_permissions'] as $table) {
            expect(CoreData::state(fn () => DB::connection($connection)->select("select count(*) from {$table}"), $connection))->toBe('42501', "{$connection} {$table}")
                ->and(CoreData::state(fn () => DB::connection($connection)->delete("delete from {$table}"), $connection))->toBe('42501', "{$connection} {$table}");
        }
    }
});

it('REQ-CORE-074 · en una organización archivada no se escriben roles ni concesiones', function () {
    OrganizationData::setStatus(RO_A, 'archivada');

    inOrganization(RO_A, function () {
        expect(CoreData::state(fn () => DB::table('roles')->insert(CoreData::role(['name' => 'Nuevo']))))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('roles')->where('id', $this->custom)->update(['name' => 'Otro'])))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('role_permissions')->insert(['role_id' => $this->custom, 'permission_id' => $this->otherPermission, 'scope' => 'propio'])))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('role_permissions')->where('id', $this->customGrant)->delete()))->toBe('55000');
    });
});
