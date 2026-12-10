<?php

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;

// Paso 0.9 · REQ-CORE-094 · INV-003: `roles:sync-templates` audita `role_permissions` con una fila por rol de sistema
// modificado (DEC-109; spec §5.7 y §10.3). Tabla auditada: role_permissions. Plantilla de datos: SyncRoleTemplatesTest.

const RS_A = OrganizationData::ORG_A;
const RS_B = OrganizationData::ORG_B;

const RS_KEYS = ['admin_organizacion', 'rrhh', 'admin_branch', 'gestor_equipo', 'coordinador_guardias', 'empleado', 'auditor_dpo', 'visualizador'];

/** Roles de sistema indicados de una organización, con ID interno por clave de sistema. */
function rsRoles(int $organization, array $keys): array
{
    $roles = [];
    foreach ($keys as $key) {
        $roles[$key] = CoreData::seed('roles', $organization, CoreData::systemRole($key));
    }

    return $roles;
}

function rsGrant(int $organization, int $role, int $permission, string $scope): void
{
    CoreData::seed('role_permissions', $organization, ['role_id' => $role, 'permission_id' => $permission, 'scope' => $scope]);
}

/** Filas `role_permissions.synced` de la organización, ordenadas por ID de rol. */
function rsAudit(int $organization): array
{
    return inOrganization($organization, fn () => DB::table('audit_logs')->where('event', 'role_permissions.synced')
        ->orderBy('auditable_id')->get()->map(fn (object $row) => [
            'actor' => $row->actor_type, 'actor_user_id' => $row->actor_user_id, 'type' => $row->auditable_type,
            'id' => $row->auditable_id, 'changes' => json_decode($row->changes, true), 'context' => json_decode($row->context, true),
        ])->all());
}

/**
 * Ejecuta `roles:sync-templates` como PROCESO real, como en producción: con `Artisan::call()` la suite no reenvía
 * `CommandStarting` y el comando no figuraría en `context`.
 *
 * @return array{int, string} código de salida y salida
 */
function rsSync(): array
{
    $process = Process::fromShellCommandline('php artisan roles:sync-templates', base_path());
    $process->setEnv(['APP_ENV' => 'local', 'CACHE_STORE' => 'redis']);
    $process->run();

    return [(int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

function rsGrantCount(int $organization): int
{
    return inOrganization($organization, fn () => DB::table('role_permissions')->count());
}

beforeEach(function () {
    $this->beforeApplicationDestroyed(function () {
        OrganizationData::purge();
        DB::connection('pgsql_owner')->delete('delete from role_template_permissions');
        CoreData::purgePermissions();
    });
    OrganizationData::createPair();
    $this->view = CoreData::permission();
    $this->edit = CoreData::permission('fic.cuadrante.editar');
    $this->publish = CoreData::permission('fic.cuadrante.publicar');
    // La «migración de fixture»: plantillas con una concesión nueva cada una.
    foreach ([['empleado', $this->view, 'equipo'], ['empleado', $this->edit, 'propio'], ['rrhh', $this->view, 'organizacion']] as [$key, $permission, $scope]) {
        DB::connection('pgsql_owner')->insert(
            'insert into role_template_permissions (role_template_id, permission_id, scope) select id, ?, ? from role_templates where system_key = ?',
            [$permission, $scope, $key],
        );
    }
    // A: `empleado` (alta, cambio de ámbito y baja), `rrhh` (alta), `visualizador` sin cambios.
    $this->rolesA = rsRoles(RS_A, RS_KEYS);
    rsGrant(RS_A, $this->rolesA['empleado'], $this->edit, 'organizacion');
    rsGrant(RS_A, $this->rolesA['empleado'], $this->publish, 'propio');
});

it('REQ-CORE-094 · INV-003 · role_permissions: una fila por rol de sistema modificado, con actor sistema, clave y ámbito, sin fila para el no afectado ni la archivada; la segunda ejecución no añade', function () {
    $rolesB = rsRoles(RS_B, RS_KEYS);
    rsGrant(RS_B, $rolesB['empleado'], $this->publish, 'propio');
    OrganizationData::setStatus(RS_B, 'archivada');
    $archivedBefore = rsGrantCount(RS_B);

    expect(rsSync()[0])->toBe(0);

    $rows = rsAudit(RS_A);
    $common = ['actor' => 'sistema', 'actor_user_id' => null, 'type' => 'role', 'context' => ['origin' => 'console', 'command' => 'roles:sync-templates']];
    $changes = [
        'fic.cuadrante.editar' => ['before' => 'organizacion', 'after' => 'propio'],
        'fic.cuadrante.publicar' => ['before' => 'propio'],
        'fic.cuadrante.ver' => ['after' => 'equipo'],
    ];
    $expected = [
        $this->rolesA['empleado'] => $changes,
        $this->rolesA['rrhh'] => ['fic.cuadrante.ver' => ['after' => 'organizacion']],
    ];
    ksort($expected);
    expect($rows)->toEqual(array_map(fn (int $role, array $changes) => $common + ['id' => $role, 'changes' => $changes], array_keys($expected), $expected))
        ->and(collect($rows)->pluck('id')->all())->not->toContain($this->rolesA['visualizador'])
        ->and(rsAudit(RS_B))->toBe([])
        ->and(rsGrantCount(RS_B))->toBe($archivedBefore);

    expect(rsSync()[0])->toBe(0)
        ->and(rsAudit(RS_A))->toEqual($rows);
});

it('REQ-CORE-094 · INV-003 · role_permissions: un rol con solo bajas cuenta como modificado', function () {
    $auditor = $this->rolesA['auditor_dpo'];
    rsGrant(RS_A, $auditor, $this->publish, 'organizacion');

    rsSync();

    $byRole = collect(rsAudit(RS_A))->keyBy('id');
    expect($byRole)->toHaveCount(3)
        ->and($byRole[$auditor]['changes'])->toBe(['fic.cuadrante.publicar' => ['before' => 'organizacion']]);
});

it('REQ-CORE-094 · INV-003 · role_permissions: si la fila no se puede escribir se revierten los cambios de esa organización y las demás siguen', function () {
    $rolesB = rsRoles(RS_B, RS_KEYS);
    rsGrant(RS_B, $rolesB['empleado'], $this->publish, 'propio');
    $beforeA = inOrganization(RS_A, fn () => DB::table('role_permissions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
    $owner = DB::connection('pgsql_owner');
    $owner->statement(sprintf("alter table audit_logs add constraint fic_sync_audit_failure check (organization_id <> %d or event <> 'role_permissions.synced') not valid", RS_A));

    try {
        [$exit, $output] = rsSync();
    } finally {
        $owner->statement('alter table audit_logs drop constraint fic_sync_audit_failure');
    }

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('SQLSTATE 23514')
        ->and(inOrganization(RS_A, fn () => DB::table('role_permissions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()))->toBe($beforeA)
        ->and(rsAudit(RS_A))->toBe([])
        ->and(count(rsAudit(RS_B)))->toBe(2);
});
