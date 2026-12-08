<?php

use App\Support\Console\SyncRoleTemplates;
use App\Support\Database\PlatformConnectionGuard;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;

// Paso 0.8 · Comando `roles:sync-templates` (INV-001, INV-002, INV-009, INV-015). REQ-PERM-002; spec §9.5, §10.2 y §12;
// DEC-84, 87 y 89; ADR-003 §11. La carrera con un archivo en curso está en SyncRoleTemplatesRaceTest.

const SY_A = OrganizationData::ORG_A;
const SY_B = OrganizationData::ORG_B;
const SY_ARCHIVED = 303;
const SY_PURGING = 404;

const SY_KEYS = [
    'admin_organizacion', 'rrhh', 'admin_branch', 'gestor_equipo',
    'coordinador_guardias', 'empleado', 'auditor_dpo', 'visualizador',
];

/** Añade (como una migración de módulo) una concesión a una plantilla. */
function syTemplate(string $systemKey, int $permissionId, string $scope): void
{
    DB::connection('pgsql_owner')->insert(
        'insert into role_template_permissions (role_template_id, permission_id, scope) select id, ?, ? from role_templates where system_key = ?',
        [$permissionId, $scope, $systemKey],
    );
}

/**
 * Los roles de sistema indicados de una organización, más un rol propio con una concesión que la plantilla no tiene.
 *
 * @param  list<string>  $keys
 * @return array<string, int> clave de sistema (y `custom`) => id del rol
 */
function syRoles(int $organization, int $permission, array $keys = SY_KEYS): array
{
    $roles = [];
    foreach ($keys as $key) {
        $roles[$key] = CoreData::seed('roles', $organization, CoreData::systemRole($key));
    }
    $roles['custom'] = CoreData::seed('roles', $organization, CoreData::role());
    CoreData::seed('role_permissions', $organization, ['role_id' => $roles['custom'], 'permission_id' => $permission, 'scope' => 'organizacion']);

    return $roles;
}

/** @return list<string> «rol:permiso:ámbito» de la organización, ordenado */
function syGrants(int $organization): array
{
    return inOrganization($organization, fn () => DB::table('role_permissions as rp')
        ->join('roles as r', 'r.id', '=', 'rp.role_id')
        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
        ->get(['r.system_key', 'p.key', 'rp.scope'])
        ->map(fn (object $g) => ($g->system_key ?? 'propio').":{$g->key}:{$g->scope}")
        ->sort()->values()->all());
}

/** Las filas completas, para demostrar que no se ha tocado nada (ni siquiera `updated_at`). */
function syRows(int $organization): array
{
    return inOrganization($organization, fn () => DB::table('role_permissions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all());
}

/**
 * @return array{int, string, list<MessageLogged>} código de salida, salida y registros de la categoría del comando
 */
function sySync(): array
{
    $logs = [];
    Event::listen(function (MessageLogged $log) use (&$logs): void {
        if ($log->message === SyncRoleTemplates::CATEGORY) {
            $logs[] = $log;
        }
    });
    $exit = Artisan::call('roles:sync-templates');
    $output = Artisan::output();
    Event::forget(MessageLogged::class);

    return [$exit, $output, $logs];
}

/** Estado de partida de cada rol de sistema ANTES de sincronizar: una concesión sobrante y otra con el ámbito viejo. */
function syStale(int $organization, array $roles, int $change, int $remove): void
{
    CoreData::seed('role_permissions', $organization, ['role_id' => $roles['empleado'], 'permission_id' => $change, 'scope' => 'organizacion']);
    CoreData::seed('role_permissions', $organization, ['role_id' => $roles['empleado'], 'permission_id' => $remove, 'scope' => 'propio']);
}

const SY_STALE = ['empleado:fic.cuadrante.editar:organizacion', 'empleado:fic.cuadrante.publicar:propio', 'propio:fic.cuadrante.ver:organizacion'];

const SY_SYNCED = [
    'empleado:fic.cuadrante.editar:propio', 'empleado:fic.cuadrante.ver:equipo',
    'propio:fic.cuadrante.ver:organizacion', 'rrhh:fic.cuadrante.ver:organizacion',
];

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
    syTemplate('empleado', $this->view, 'equipo');
    syTemplate('empleado', $this->edit, 'propio');
    syTemplate('rrhh', $this->view, 'organizacion');
});

it('REQ-PERM-002 · sincroniza las organizaciones activa y suspendida: altas, cambios de ámbito y bajas, sin tocar los roles propios', function () {
    foreach ([SY_A, SY_B] as $organization) {
        syStale($organization, syRoles($organization, $this->view), $this->edit, $this->publish);
        expect(syGrants($organization))->toBe(SY_STALE);
    }
    OrganizationData::setStatus(SY_B, 'suspendida');
    $custom = fn (int $organization) => array_values(array_filter(syRows($organization), fn (array $row) => $row['scope'] === 'organizacion' && $row['permission_id'] === $this->view && inOrganization($organization, fn () => DB::table('roles')->where('id', $row['role_id'])->value('system_key')) === null));
    $customBefore = [$custom(SY_A), $custom(SY_B)];

    [$exit, , $logs] = sySync();

    expect($exit)->toBe(0)
        ->and(syGrants(SY_A))->toBe(SY_SYNCED)
        ->and(syGrants(SY_B))->toBe(SY_SYNCED)
        ->and([$custom(SY_A), $custom(SY_B)])->toBe($customBefore)
        ->and($logs)->toHaveCount(1)
        ->and($logs[0]->level)->toBe('info')
        ->and($logs[0]->context)->toBe([
            'event.category' => 'roles.templates_synced',
            'organizations_synced' => 2, 'organizations_skipped' => 0, 'organizations_failed' => 0,
            'organizations_incomplete' => 0, 'system_roles_missing' => 0,
            'grants_added' => 4, 'grants_changed' => 2, 'grants_removed' => 2, 'invalid_template_grants' => 0,
            'platform_unavailable' => 0, 'lock_busy' => 0,
        ]);
});

it('REQ-PERM-002 · no toca las organizaciones archivada ni en_purga, aunque la base de datos admitiría escribirlas (DEC-89)', function () {
    $before = [];
    foreach ([SY_ARCHIVED, SY_PURGING] as $organization) {
        OrganizationData::create($organization);
        syStale($organization, syRoles($organization, $this->view), $this->edit, $this->publish);
        OrganizationData::setStatus($organization, 'archivada');
    }
    OrganizationData::setStatus(SY_PURGING, 'en_purga');
    foreach ([SY_ARCHIVED, SY_PURGING] as $organization) {
        $before[$organization] = syRows($organization);
    }
    syRoles(SY_A, $this->view);
    syRoles(SY_B, $this->view);

    [$exit, , $logs] = sySync();

    expect($exit)->toBe(0)
        ->and(syRows(SY_ARCHIVED))->toBe($before[SY_ARCHIVED])
        ->and(syRows(SY_PURGING))->toBe($before[SY_PURGING])
        ->and(syGrants(SY_A))->toBe(SY_SYNCED)
        ->and($logs[0]->context['organizations_synced'])->toBe(2)
        ->and($logs[0]->context['organizations_skipped'])->toBe(2);
});

it('REQ-PERM-002 · ejecutado dos veces no cambia nada: mismas filas y contadores de concesiones a cero', function () {
    syStale(SY_A, syRoles(SY_A, $this->view), $this->edit, $this->publish);
    syRoles(SY_B, $this->view);
    sySync();
    $rows = [syRows(SY_A), syRows(SY_B)];

    [$exit, , $logs] = sySync();

    expect($exit)->toBe(0)
        ->and([syRows(SY_A), syRows(SY_B)])->toBe($rows)
        ->and($logs[0]->context)->toMatchArray(['grants_added' => 0, 'grants_changed' => 0, 'grants_removed' => 0]);
});

it('REQ-PERM-002 · restaura la conexión por defecto al terminar bien y también cuando falla con una excepción', function () {
    syRoles(SY_A, $this->view);
    syRoles(SY_B, $this->view);
    $default = DB::getDefaultConnection();

    sySync();
    expect(DB::getDefaultConnection())->toBe($default);

    config(['database.connections.'.PlatformConnectionGuard::CONNECTION.'.password' => 'contrasena-erronea-sintetica']);
    DB::purge(PlatformConnectionGuard::CONNECTION);

    expect(fn () => Artisan::call('roles:sync-templates'))->toThrow(Exception::class)
        ->and(DB::getDefaultConnection())->toBe($default);
});

it('REQ-PERM-002 · con la conexión de plataforma sin su rol no enumera cero en silencio: sale con error y no escribe', function () {
    syRoles(SY_A, $this->view);
    $before = syRows(SY_A);
    $key = 'database.connections.'.PlatformConnectionGuard::CONNECTION;
    config([
        "{$key}.username" => config('database.connections.pgsql.username'),
        "{$key}.password" => config('database.connections.pgsql.password'),
    ]);
    DB::purge(PlatformConnectionGuard::CONNECTION);
    // La guarda de plataforma va antes que las plantillas: la concesión inválida ni se llega a leer.
    syTemplate('visualizador', CoreData::permission('fic.guardia.ver', '{propio}'), 'organizacion');

    [$exit, $output, $logs] = sySync();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('horarios_platform')
        ->and(syRows(SY_A))->toBe($before)
        ->and($logs)->toHaveCount(1)
        ->and($logs[0]->level)->toBe('error')
        ->and($logs[0]->context)->toMatchArray(['event.category' => 'roles.templates_synced', 'platform_unavailable' => 1, 'invalid_template_grants' => 0]);
});

/** Pide el bloqueo de ejecución única desde la conexión de aplicación (otra sesión) y, si lo obtiene, lo suelta. */
function syRunLockIsFree(): bool
{
    $app = DB::connection('pgsql');
    $free = (bool) $app->selectOne("select pg_try_advisory_lock(hashtextextended('roles:sync-templates', 0)) as ok")->ok;
    if ($free) {
        $app->select("select pg_advisory_unlock(hashtextextended('roles:sync-templates', 0))");
    }

    return $free;
}

it('REQ-PERM-002 · con otra ejecución en curso sale con error sin leer plantillas ni escribir, y registra el rechazo', function () {
    syRoles(SY_A, $this->view);
    $before = syRows(SY_A);
    // Concesión inválida: si el comando leyera las plantillas antes de pedir el bloqueo, la contaría.
    syTemplate('visualizador', CoreData::permission('fic.guardia.ver', '{propio}'), 'organizacion');
    $other = DB::connection('pgsql');   // segunda sesión: el comando usa la de horarios_owner
    $other->select("select pg_advisory_lock(hashtextextended('roles:sync-templates', 0))");

    try {
        [$exit, $output, $logs] = sySync();
        // El rechazado no suelta el bloqueo ajeno.
        $stillHeld = $other->selectOne("select count(*) as n from pg_locks where locktype = 'advisory' and granted and pid = pg_backend_pid()")->n;
    } finally {
        $other->select("select pg_advisory_unlock(hashtextextended('roles:sync-templates', 0))");
    }

    expect($exit)->not->toBe(0)
        ->and($output)->toContain(__('roles.console.lock_busy'))
        ->and($stillHeld)->toBe(1)
        ->and(syRows(SY_A))->toBe($before)
        ->and($logs)->toHaveCount(1)
        ->and($logs[0]->level)->toBe('error')
        ->and($logs[0]->context)->toMatchArray(['lock_busy' => 1, 'invalid_template_grants' => 0, 'organizations_synced' => 0]);
});

it('REQ-PERM-002 · suelta el bloqueo de ejecución al terminar, también cuando falla con una excepción', function () {
    syRoles(SY_A, $this->view);
    syRoles(SY_B, $this->view);

    [$exit] = sySync();
    expect($exit)->toBe(0)->and(syRunLockIsFree())->toBeTrue();

    config(['database.connections.'.PlatformConnectionGuard::CONNECTION.'.password' => 'contrasena-erronea-sintetica']);
    DB::purge(PlatformConnectionGuard::CONNECTION);

    expect(fn () => Artisan::call('roles:sync-templates'))->toThrow(Exception::class)
        ->and(syRunLockIsFree())->toBeTrue();
});

it('REQ-PERM-002 · una concesión de plantilla con un ámbito que el permiso no admite aborta antes de escribir en ninguna organización', function () {
    syStale(SY_A, syRoles(SY_A, $this->view), $this->edit, $this->publish);
    $before = syRows(SY_A);
    syTemplate('visualizador', CoreData::permission('fic.guardia.ver', '{propio}'), 'organizacion');

    [$exit, $output, $logs] = sySync();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('fic.guardia.ver')
        ->and(syRows(SY_A))->toBe($before)
        ->and($logs[0]->level)->toBe('error')
        ->and($logs[0]->context)->toMatchArray(['invalid_template_grants' => 1, 'organizations_synced' => 0]);
});

it('REQ-PERM-002 · si una organización falla se revierte entera, las demás se sincronizan y la salida es de error', function () {
    foreach ([SY_A, SY_B] as $organization) {
        syStale($organization, syRoles($organization, $this->view), $this->edit, $this->publish);
    }
    $owner = DB::connection('pgsql_owner');
    // Solo el ALTA falla en A (`NOT VALID` no revisa lo existente): la baja y el cambio previos deben revertirse.
    $owner->statement("alter table role_permissions add constraint fic_sync_failure check (organization_id <> 101 or scope <> 'equipo') not valid");

    try {
        [$exit, $output, $logs] = sySync();
    } finally {
        $owner->statement('alter table role_permissions drop constraint fic_sync_failure');
    }

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('101', 'SQLSTATE 23514')
        ->and($output)->not->toContain('role_permissions')   // nunca el mensaje de la excepción
        ->and(syGrants(SY_A))->toBe(SY_STALE)
        ->and(syGrants(SY_B))->toBe(SY_SYNCED)
        ->and($logs[0]->level)->toBe('error')
        ->and($logs[0]->context)->toMatchArray(['organizations_synced' => 1, 'organizations_failed' => 1]);
});

it('REQ-PERM-002 · si faltan roles de sistema sincroniza los que hay, no los crea y sale con error', function () {
    syRoles(SY_A, $this->view, ['empleado']);
    syRoles(SY_B, $this->view);

    [$exit, $output, $logs] = sySync();

    expect($exit)->not->toBe(0)
        ->and($output)->toContain('rrhh')
        ->and(syGrants(SY_A))->toBe(['empleado:fic.cuadrante.editar:propio', 'empleado:fic.cuadrante.ver:equipo', 'propio:fic.cuadrante.ver:organizacion'])
        ->and(syGrants(SY_B))->toBe(SY_SYNCED)
        ->and(inOrganization(SY_A, fn () => DB::table('roles')->whereNotNull('system_key')->count()))->toBe(1)
        ->and($logs[0]->level)->toBe('error')
        ->and($logs[0]->context)->toMatchArray(['organizations_synced' => 2, 'organizations_incomplete' => 1, 'system_roles_missing' => 7]);
});

it('REQ-PERM-002 · las 8 claves de nombre de las plantillas están traducidas en es, en y pt-PT', function () {
    $keys = DB::table('role_templates')->orderBy('id')->pluck('name_key')->all();

    expect($keys)->toBe(array_map(fn (string $key) => "roles.system.{$key}", SY_KEYS));
    foreach (['es', 'en', 'pt_PT'] as $locale) {
        foreach ($keys as $key) {
            expect(Lang::hasForLocale($key, $locale))->toBeTrue("{$locale}: {$key}");
        }
    }
});
