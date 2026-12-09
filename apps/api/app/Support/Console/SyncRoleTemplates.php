<?php

declare(strict_types=1);

namespace App\Support\Console;

use App\Support\Audit\AuditRecorder;
use App\Support\Database\OrganizationSchema;
use App\Support\Database\PlatformConnectionGuard;
use App\Support\Organization\OrganizationContext;
use App\Support\Permissions\PermissionScopeNotApplicable;
use App\Support\Permissions\PermissionScopes;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sincronización de las plantillas globales de rol con los roles de sistema de cada organización (spec 0.8 §9.5 y §12;
 * ADR-003 §11; DEC-84 y DEC-87; REQ-PERM-002). Se ejecuta tras las migraciones que cambien una plantilla, solo desde el
 * servicio `tools`, y es idempotente.
 *
 * Dos conexiones: la de plataforma SOLO enumera `(id, status)` de la raíz; la de `horarios_owner` es la conexión por
 * defecto mientras dura el comando (así `runFor()` abre en ella la transacción y fija el contexto; el disparador de
 * roles de sistema solo la exime a ella) y se restaura siempre al salir. Se sincronizan `activa` y `suspendida`.
 *
 * El disparador de organización archivada no frena a `horarios_owner` (DEC-89): la exclusión es de este comando. En la
 * transacción de cada organización se toma el bloqueo consultivo compartido de spec §5.5 y DESPUÉS se lee el estado, de
 * modo que un archivo en curso o posterior a la enumeración no se pisa (#85).
 *
 * Iguala los `role_permissions` de los roles de sistema con la plantilla (altas, cambios de ámbito y bajas); no toca
 * roles propios y NO crea roles de sistema (el alta de organización es del 1.6).
 *
 * Una sola ejecución a la vez: bloqueo consultivo de SESIÓN en la conexión de `horarios_owner`, tomado sin esperar antes
 * de enumerar y de leer las plantillas, y soltado siempre al salir (la conexión puede reutilizarse en el mismo proceso).
 *
 * Fallos, nunca en silencio (código de salida distinto de cero):
 * - Otra ejecución en curso: no se lee ni se escribe nada.
 * - La conexión de plataforma sin su rol: no se escribe nada (enumeraría cero organizaciones).
 * - Una concesión de plantilla con un ámbito que su permiso no admite: no se escribe en ninguna organización.
 * - Error en una organización: su transacción se revierte entera y se sigue con las demás.
 * - Organización sin alguno de los roles de sistema: se sincronizan los que tiene y se avisa.
 *
 * El registro lleva solo `event.category` y contadores; la salida de consola, además, el ID interno de las
 * organizaciones con incidencias (nunca nombres ni datos personales, y nunca el mensaje de la excepción).
 */
final class SyncRoleTemplates extends Command
{
    public const CATEGORY = 'roles.templates_synced';

    /** Evento de auditoría de una fila por rol de sistema modificado (REQ-CORE-094, DEC-109). */
    public const AUDIT_EVENT = 'role_permissions.synced';

    private const OWNER_CONNECTION = 'pgsql_owner';

    private const RUN_LOCK = 'roles:sync-templates';

    private const SYNCABLE_STATUSES = ['activa', 'suspendida'];

    protected $signature = 'roles:sync-templates';

    protected $description = 'Iguala los permisos de los roles de sistema de cada organización con las plantillas globales.';

    public function handle(DatabaseManager $db, OrganizationContext $context, PermissionScopes $scopes, AuditRecorder $audit): int
    {
        $previous = $db->getDefaultConnection();
        $db->setDefaultConnection(self::OWNER_CONNECTION);

        try {
            return $this->synchronize($db, $context, $scopes, $audit);
        } finally {
            $db->setDefaultConnection($previous);
        }
    }

    private function synchronize(DatabaseManager $db, OrganizationContext $context, PermissionScopes $scopes, AuditRecorder $audit): int
    {
        $owner = $db->connection(self::OWNER_CONNECTION);
        $counters = [
            'organizations_synced' => 0,
            'organizations_skipped' => 0,
            'organizations_failed' => 0,
            'organizations_incomplete' => 0,
            'system_roles_missing' => 0,
            'grants_added' => 0,
            'grants_changed' => 0,
            'grants_removed' => 0,
            'invalid_template_grants' => 0,
            'platform_unavailable' => 0,
            'lock_busy' => 0,
        ];

        if (! $owner->selectOne('select pg_try_advisory_lock(hashtextextended(?, 0)) as acquired', [self::RUN_LOCK])->acquired) {
            $this->components->error(__('roles.console.lock_busy'));
            $counters['lock_busy'] = 1;

            return $this->finish($counters);
        }

        try {
            return $this->synchronizeAll($db, $owner, $context, $scopes, $audit, $counters);
        } finally {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [self::RUN_LOCK]);
        }
    }

    /** @param  array<string, int>  $counters */
    private function synchronizeAll(DatabaseManager $db, Connection $owner, OrganizationContext $context, PermissionScopes $scopes, AuditRecorder $audit, array $counters): int
    {
        $organizations = $this->enumerate($db);
        if ($organizations === null) {
            $this->components->error(__('roles.console.platform_unavailable'));
            $counters['platform_unavailable'] = 1;

            return $this->finish($counters);
        }

        [$templates, $invalid] = $this->templates($owner, $scopes);
        if ($invalid !== []) {
            foreach ($invalid as [$systemKey, $error]) {
                $this->components->error(__('roles.console.invalid_template_grant', [
                    'role' => $systemKey, 'permission' => $error->permissionKey, 'scope' => $error->scope,
                ]));
            }
            $counters['invalid_template_grants'] = count($invalid);

            return $this->finish($counters);
        }

        foreach ($organizations as $organizationId => $status) {
            if (! in_array($status, self::SYNCABLE_STATUSES, true)) {
                $counters['organizations_skipped']++;

                continue;
            }

            try {
                $result = $context->runFor($organizationId, fn (): ?array => $this->synchronizeOrganization($owner, $audit, $organizationId, $templates));
            } catch (Throwable $e) {
                $counters['organizations_failed']++;
                // Nunca el mensaje (en una QueryException lleva valores de la fila): clase y, si es de base de datos, SQLSTATE.
                $this->components->error(__('roles.console.organization_failed', [
                    'id' => $organizationId,
                    'error' => $e::class.($e instanceof QueryException ? ' SQLSTATE '.$e->getCode() : ''),
                ]));

                continue;
            }

            if ($result === null) {
                $counters['organizations_skipped']++;

                continue;
            }

            $counters['organizations_synced']++;
            $counters['grants_added'] += $result['added'];
            $counters['grants_changed'] += $result['changed'];
            $counters['grants_removed'] += $result['removed'];

            if ($result['missing'] !== []) {
                $counters['organizations_incomplete']++;
                $counters['system_roles_missing'] += count($result['missing']);
                $this->components->error(__('roles.console.system_roles_missing', [
                    'id' => $organizationId, 'roles' => implode(', ', $result['missing']),
                ]));
            }
        }

        return $this->finish($counters);
    }

    /**
     * Las plantillas con sus concesiones, todas validadas contra `permissions.applicable_scopes` antes de escribir nada.
     *
     * @return array{array<string, array<int, string>>, list<array{string, PermissionScopeNotApplicable}>}
     *                                                                                                     [clave de sistema => [permission_id => ámbito], concesiones inválidas]
     */
    private function templates(Connection $owner, PermissionScopes $scopes): array
    {
        $rows = $owner->table('role_templates as t')
            ->leftJoin('role_template_permissions as tp', 'tp.role_template_id', '=', 't.id')
            ->leftJoin('permissions as p', 'p.id', '=', 'tp.permission_id')
            ->orderBy('t.id')->orderBy('p.id')
            ->get(['t.system_key', 'tp.permission_id', 'tp.scope', 'p.key', $owner->raw('array_to_json(p.applicable_scopes) as applicable_scopes')]);

        $templates = [];
        $invalid = [];
        foreach ($rows as $row) {
            $systemKey = (string) $row->system_key;
            $templates[$systemKey] ??= [];
            if ($row->permission_id === null) {
                continue;   // plantilla sin concesiones: su rol de sistema queda sin ninguna
            }

            try {
                $scopes->assertApplicable((string) $row->key, (array) json_decode((string) $row->applicable_scopes, true), (string) $row->scope);
            } catch (PermissionScopeNotApplicable $e) {
                $invalid[] = [$systemKey, $e];

                continue;
            }
            $templates[$systemKey][(int) $row->permission_id] = (string) $row->scope;
        }

        return [$templates, $invalid];
    }

    /**
     * `(id, status)` de la raíz con la conexión de plataforma (consulta propia: `ActiveOrganizations` omitiría las
     * suspendidas). `null` si la conexión no tiene el rol previsto: sin BYPASSRLS enumeraría cero filas en silencio.
     *
     * @return array<int, string>|null
     */
    private function enumerate(DatabaseManager $db): ?array
    {
        $platform = $db->connection(PlatformConnectionGuard::CONNECTION);

        $role = $platform->selectOne('select rolname, rolbypassrls, rolsuper from pg_roles where rolname = current_user');
        if ($role === null || ! $role->rolbypassrls || $role->rolsuper || $role->rolname !== PlatformConnectionGuard::ROLE) {
            return null;
        }

        $organizations = [];
        foreach ($platform->table(OrganizationSchema::ROOT_TABLE)->orderBy('id')->get(['id', 'status']) as $row) {
            $organizations[(int) $row->id] = (string) $row->status;
        }

        return $organizations;
    }

    /**
     * Se ejecuta dentro de `runFor()`: una transacción de `horarios_owner` con el contexto de la organización. Además de
     * la RLS, cada sentencia lleva su predicado `organization_id`.
     *
     * @param  array<string, array<int, string>>  $templates
     * @return array{added: int, changed: int, removed: int, missing: list<string>}|null `null` si ya no es sincronizable
     */
    private function synchronizeOrganization(Connection $owner, AuditRecorder $audit, int $organizationId, array $templates): ?array
    {
        // El mismo bloqueo que los disparadores de estado (spec §5.5). El estado se lee DESPUÉS: si había un archivo en
        // curso, aquí se espera a que confirme y la lectura ya lo ve (READ COMMITTED).
        $owner->select("select pg_advisory_xact_lock_shared(hashtextextended('organizations:' || ?::bigint, 0))", [$organizationId]);
        $status = $owner->table(OrganizationSchema::ROOT_TABLE)->where('id', $organizationId)->value('status');
        if (! in_array($status, self::SYNCABLE_STATUSES, true)) {
            return null;
        }

        $roles = $owner->table('roles')->where('organization_id', $organizationId)->whereNotNull('system_key')
            ->pluck('id', 'system_key')->all();

        $current = [];
        foreach ($owner->table('role_permissions')->where('organization_id', $organizationId)->whereIn('role_id', array_values($roles))
            ->get(['id', 'role_id', 'permission_id', 'scope']) as $grant) {
            $current[(int) $grant->role_id][(int) $grant->permission_id] = $grant;
        }

        $missing = [];
        $inserts = [];
        $changes = [];
        $removals = [];
        /** @var array<int, array{added: array<int, string>, changed: array<int, array{string, string}>, removed: array<int, string>}> $perRole */
        $perRole = [];
        foreach ($templates as $systemKey => $grants) {
            if (! isset($roles[$systemKey])) {
                $missing[] = $systemKey;

                continue;
            }
            $roleId = (int) $roles[$systemKey];

            foreach ($grants as $permissionId => $scope) {
                $grant = $current[$roleId][$permissionId] ?? null;
                if ($grant === null) {
                    $inserts[] = ['organization_id' => $organizationId, 'role_id' => $roleId, 'permission_id' => $permissionId, 'scope' => $scope];
                    $perRole[$roleId]['added'][$permissionId] = $scope;
                } elseif ($grant->scope !== $scope) {
                    $changes[(int) $grant->id] = $scope;
                    $perRole[$roleId]['changed'][$permissionId] = [(string) $grant->scope, $scope];
                }
            }
            foreach ($current[$roleId] ?? [] as $permissionId => $grant) {
                if (! isset($grants[$permissionId])) {
                    $removals[] = (int) $grant->id;
                    $perRole[$roleId]['removed'][$permissionId] = (string) $grant->scope;
                }
            }
        }

        if ($removals !== []) {
            $owner->table('role_permissions')->where('organization_id', $organizationId)->whereIn('id', $removals)->delete();
        }
        foreach ($changes as $grantId => $scope) {
            $owner->table('role_permissions')->where('organization_id', $organizationId)->where('id', $grantId)
                ->update(['scope' => $scope, 'updated_at' => $owner->raw('now()')]);
        }
        foreach (array_chunk($inserts, 500) as $chunk) {
            $owner->table('role_permissions')->insert($chunk);
        }

        $this->audit($owner, $audit, $perRole);

        return ['added' => count($inserts), 'changed' => count($changes), 'removed' => count($removals), 'missing' => $missing];
    }

    /**
     * Una fila `role_permissions.synced` por rol de sistema modificado (un rol con solo bajas cuenta como modificado; uno
     * sin cambios no deja fila), en el `audit_logs` de la organización del contexto vigente, en la misma transacción y
     * conexión que los cambios: si no se puede escribir, la excepción revierte los de esta organización (REQ-CORE-094).
     * `changes` lleva la clave del permiso y su ámbito como valor-código (DEC-96).
     *
     * @param  array<int, array{added?: array<int, string>, changed?: array<int, array{string, string}>, removed?: array<int, string>}>  $perRole
     */
    private function audit(Connection $owner, AuditRecorder $audit, array $perRole): void
    {
        if ($perRole === []) {
            return;
        }

        $permissionIds = [];
        foreach ($perRole as $role) {
            $permissionIds = [...$permissionIds, ...array_keys($role['added'] ?? []), ...array_keys($role['changed'] ?? []), ...array_keys($role['removed'] ?? [])];
        }
        $keys = $owner->table('permissions')->whereIn('id', array_values(array_unique($permissionIds)))->pluck('key', 'id')->all();

        ksort($perRole);
        foreach ($perRole as $roleId => $role) {
            $entries = [];
            foreach ($role['added'] ?? [] as $permissionId => $scope) {
                $entries[(string) $keys[$permissionId]] = ['after' => $scope];
            }
            foreach ($role['changed'] ?? [] as $permissionId => [$before, $after]) {
                $entries[(string) $keys[$permissionId]] = ['before' => $before, 'after' => $after];
            }
            foreach ($role['removed'] ?? [] as $permissionId => $scope) {
                $entries[(string) $keys[$permissionId]] = ['before' => $scope];
            }
            ksort($entries);

            $audit->recordExplicit('roles', $roleId, self::AUDIT_EVENT, $entries);
        }
    }

    /** @param  array<string, int>  $counters */
    private function finish(array $counters): int
    {
        $failed = $counters['organizations_failed'] + $counters['organizations_incomplete'] + $counters['invalid_template_grants']
            + $counters['platform_unavailable'] + $counters['lock_busy'] > 0;

        Log::log($failed ? 'error' : 'info', self::CATEGORY, ['event.category' => self::CATEGORY] + $counters);

        $message = __('roles.console.summary', [
            'synced' => $counters['organizations_synced'],
            'skipped' => $counters['organizations_skipped'],
            'failed' => $counters['organizations_failed'],
            'incomplete' => $counters['organizations_incomplete'],
            'added' => $counters['grants_added'],
            'changed' => $counters['grants_changed'],
            'removed' => $counters['grants_removed'],
        ]);
        $failed ? $this->components->warn($message) : $this->components->info($message);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
