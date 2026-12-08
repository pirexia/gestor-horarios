<?php

use App\Support\Permissions\PermissionScopeNotApplicable;
use App\Support\Permissions\PermissionScopes;
use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;

// Paso 0.8 · Ámbito del permiso dentro del rol (INV-002, INV-010, INV-015). REQ-PERM-003; spec §5.1 y §9.5; DEC-64.

const RP_A = OrganizationData::ORG_A;

beforeEach(function () {
    $this->beforeApplicationDestroyed(function () {
        OrganizationData::purge();
        CoreData::purgePermissions();
    });
    OrganizationData::createPair();
    $this->permission = CoreData::permission('fic.turno.ver', '{equipo,propio}');
    $this->role = CoreData::seed('roles', RP_A, CoreData::role());
});

/** `applicable_scopes` del permiso tal como está en el catálogo.  @return list<string> */
function applicableScopesOf(int $permissionId): array
{
    return json_decode(DB::selectOne('select to_json(applicable_scopes) as scopes from permissions where id = ?', [$permissionId])->scopes, true);
}

it('REQ-PERM-003 · el servidor admite los ámbitos de applicable_scopes del permiso', function (string $scope) {
    (new PermissionScopes)->assertApplicable('fic.turno.ver', applicableScopesOf($this->permission), $scope);
})->with(['equipo', 'propio'])->throwsNoExceptions();

it('REQ-PERM-003 · el servidor rechaza con un error tipado un ámbito que el permiso no admite', function (string $scope) {
    try {
        (new PermissionScopes)->assertApplicable('fic.turno.ver', applicableScopesOf($this->permission), $scope);
        $this->fail('Debía rechazar el ámbito');
    } catch (PermissionScopeNotApplicable $e) {
        expect($e->permissionKey)->toBe('fic.turno.ver')
            ->and($e->scope)->toBe($scope)
            ->and($e->applicableScopes)->toBe(['equipo', 'propio']);
    }
})->with(['organizacion', 'branch', 'todo', 'Propio', '']);

it('REQ-PERM-003 · sin ámbitos aplicables no se admite ninguno (denegar por defecto)', function () {
    expect(fn () => (new PermissionScopes)->assertApplicable('fic.desconocido.ver', [], 'propio'))
        ->toThrow(PermissionScopeNotApplicable::class);
});

it('REQ-PERM-003 · la base de datos rechaza un ámbito fuera de los cuatro valores', function (string $scope) {
    inOrganization(RP_A, function () use ($scope) {
        expect(CoreData::state(fn () => DB::table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $this->permission, 'scope' => $scope])))->toBe('23514');
    });
})->with(['todo', 'Propio', '']);

it('REQ-PERM-003 · un permiso se concede una sola vez por rol y debe existir', function () {
    inOrganization(RP_A, function () {
        $insert = fn (int $permission, string $scope): string => CoreData::state(fn () => DB::table('role_permissions')->insert(['role_id' => $this->role, 'permission_id' => $permission, 'scope' => $scope]));

        expect($insert($this->permission, 'propio'))->toBe('ok')
            ->and($insert($this->permission, 'equipo'))->toBe('23505')
            ->and($insert($this->permission + 1000, 'propio'))->toBe('23503');
    });
});

it('REQ-PERM-003 · role_permissions no tiene columna de efecto: no hay denegaciones (DEC-64)', function () {
    $columns = array_column(DB::select(
        "select column_name from information_schema.columns where table_schema = 'public' and table_name = 'role_permissions' order by column_name collate \"C\"",
    ), 'column_name');

    expect($columns)->toBe(['created_at', 'id', 'organization_id', 'permission_id', 'role_id', 'scope', 'updated_at']);
});
