<?php

/*
|--------------------------------------------------------------------------
| Consola del E2E real (paso 0.9, entrega 3: REQ-CORE-093 y REQ-CORE-094)
|--------------------------------------------------------------------------
|
|   php tests/Fixtures/E2E/console.php <prepare|purge|sync|dump> [public_id de la organización, solo purge]
|
| Vía SOLO DE TESTING para que el spec de Playwright (`console-audit.real.spec.ts`) ejecute contra la base del E2E los
| comandos de plataforma (`organizations:purge-queue`, `roles:sync-templates`) y lea sus rastros como `horarios_owner`
| (propietario de las tablas de auditoría). Nada de esto existe en producción: `tests/` no entra en la imagen (DEC-43) y
| no se concede ningún privilegio nuevo. Recibe las mismas credenciales que la siembra (DB_OWNER_*, DB_PLATFORM_*,
| DB_RESOLVER_*) y se niega a correr con la misma guarda (E2ESeedGuard): APP_ENV=testing, base `_test` o `_e2e`, host local.
|
| Acciones (lista cerrada; no ejecuta nada más):
|   prepare   estado sintético idempotente: roles de sistema con permisos desfasados respecto de una plantilla ampliada
|             (el equivalente de una migración que añade un permiso), trabajos encolados de A y de B. Devuelve el estado.
|   purge     `organizations:purge-queue --organization=<public_id> --force` como proceso real.
|   sync      `roles:sync-templates` como proceso real.
|   dump      rastros: `platform_audit_logs`, filas `role_permissions.synced` de A y de B (solo de los roles vigentes: `prepare` los recrea y el rastro es de solo anexar) y trabajos por organización.
|
| La última línea de la salida es `E2E_CONSOLE_RESULT=<json>`; el resto (aviso del proveedor de compose, etc.) se ignora.
*/

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\E2E\E2ESeedGuard;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

$root = dirname(__DIR__, 3);
chdir($root);

require $root.'/vendor/autoload.php';

$fail = static function (string $message): never {
    fwrite(STDERR, 'console.php: '.$message.PHP_EOL);
    exit(1);
};

$refusal = E2ESeedGuard::refusal(getenv());
if ($refusal !== null) {
    $fail('se niega a correr: '.$refusal);
}

$action = $argv[1] ?? '';
$publicId = $argv[2] ?? '';
if (! in_array($action, ['prepare', 'purge', 'sync', 'dump'], true)) {
    $fail('acción no admitida (prepare, purge, sync o dump).');
}
if ($action === 'purge' && preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/D', $publicId) !== 1) {
    $fail('purge necesita el public_id (ULID en minúsculas) de la organización.');
}

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$organizations = ['A' => OrganizationData::ORG_A, 'B' => OrganizationData::ORG_B];
$systemKeys = ['admin_organizacion', 'rrhh', 'admin_branch', 'gestor_equipo', 'coordinador_guardias', 'empleado', 'auditor_dpo', 'visualizador'];
$owner = DB::connection('pgsql_owner');

/** @return list<array<string, mixed>> */
$rows = static fn (string $sql, array $bindings = []): array => array_map(static fn (object $row): array => (array) $row, $owner->select($sql, $bindings));

$dump = static function () use ($rows, $organizations, $owner): array {
    $audit = [];
    foreach ($organizations as $key => $id) {
        $audit[$key] = $owner->transaction(static function () use ($owner, $id) {
            ProbeData::context($id, 'pgsql_owner');

            return array_map(static fn (object $row): array => [
                'actor_type' => $row->actor_type, 'actor_user_id' => $row->actor_user_id, 'event' => $row->event,
                'auditable_type' => $row->auditable_type, 'auditable_id' => $row->auditable_id,
                'changes' => json_decode($row->changes, true), 'context' => json_decode($row->context, true),
            ], $owner->select("select * from audit_logs where event = 'role_permissions.synced' and auditable_id in (select id from roles) order by auditable_id"));
        });
    }

    return [
        'platform' => array_map(static fn (array $row): array => array_merge($row, [
            'context' => json_decode((string) $row['context'], true),
        ]), $rows('select id, event, actor_type, affected_organization_id, context, request_id from platform_audit_logs order by id')),
        'audit' => $audit,
        'jobs' => array_column($rows("select (payload::jsonb ->> 'organization_id')::int as organization_id, count(*)::int as n from jobs group by 1"), 'n', 'organization_id'),
    ];
};

$result = [];
switch ($action) {
    case 'prepare':
        // Idempotente: parte siempre del mismo estado.
        $owner->delete('delete from jobs');
        foreach ($organizations as $id) {
            $owner->transaction(static function () use ($owner, $id): void {
                ProbeData::context($id, 'pgsql_owner');
                $owner->delete('delete from role_permissions');
                $owner->delete('delete from roles');
            });
        }
        $owner->delete('delete from role_template_permissions');
        CoreData::purgePermissions();

        $view = CoreData::permission('fic.cuadrante.ver');
        $edit = CoreData::permission('fic.cuadrante.editar');
        $publish = CoreData::permission('fic.cuadrante.publicar');
        // La «migración» que amplía las plantillas: `empleado` y `rrhh` ganan permisos; `visualizador` no cambia.
        foreach ([['empleado', $view, 'equipo'], ['empleado', $edit, 'propio'], ['rrhh', $view, 'organizacion']] as [$key, $permission, $scope]) {
            $owner->insert(
                'insert into role_template_permissions (role_template_id, permission_id, scope) select id, ?, ? from role_templates where system_key = ?',
                [$permission, $scope, $key],
            );
        }
        $state = [];
        foreach ($organizations as $key => $id) {
            $roles = [];
            foreach ($systemKeys as $systemKey) {
                $roles[$systemKey] = CoreData::seed('roles', $id, CoreData::systemRole($systemKey));
            }
            // `empleado`: cambio de ámbito de un permiso y baja de otro (más el alta que trae la plantilla).
            CoreData::seed('role_permissions', $id, ['role_id' => $roles['empleado'], 'permission_id' => $edit, 'scope' => 'organizacion']);
            CoreData::seed('role_permissions', $id, ['role_id' => $roles['empleado'], 'permission_id' => $publish, 'scope' => 'propio']);
            $state[$key] = ['internalId' => $id, 'publicId' => OrganizationData::publicId($id), 'roles' => $roles];
        }
        // Trabajos sintéticos: A con dos pendientes y uno reservado (la purga no lo borra); B con uno, que debe sobrevivir.
        foreach ([[OrganizationData::ORG_A, false], [OrganizationData::ORG_A, false], [OrganizationData::ORG_A, true], [OrganizationData::ORG_B, false]] as [$id, $reserved]) {
            $owner->table('jobs')->insert([
                'queue' => 'default', 'attempts' => 0, 'reserved_at' => $reserved ? time() : null, 'available_at' => time(), 'created_at' => time(),
                'payload' => json_encode(['uuid' => (string) Str::uuid(), 'organization_id' => $id, 'secreto' => 'CENTINELA-SINTETICO-PAYLOAD-DE-TRABAJO']),
            ]);
        }
        $result = ['organizations' => $state] + $dump();
        break;

    case 'purge':
    case 'sync':
        $command = $action === 'purge' ? 'organizations:purge-queue --organization='.$publicId.' --force' : 'roles:sync-templates';
        $process = Process::fromShellCommandline('php artisan '.$command, $root);
        // Como un proceso real de producción: en `testing` la suite no reenvía `CommandStarting` (y el comando no figuraría en
        // `context`) y la caché `array` no se admite fuera de ella. El resto del entorno (credenciales incluidas) se hereda.
        $process->setEnv(['APP_ENV' => 'local', 'CACHE_STORE' => 'redis']);
        $process->setTimeout(120);
        $process->run();
        $result = ['exitCode' => $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput()] + $dump();
        break;

    case 'dump':
        $result = $dump();
        break;
}

fwrite(STDOUT, 'E2E_CONSOLE_RESULT='.json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
