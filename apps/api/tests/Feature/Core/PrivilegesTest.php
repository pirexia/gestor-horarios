<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Privilegios explícitos y cuarto rol (INV-001, INV-015). REQ-CORE-061, con la raíz `organizations` y sus
// privilegios por columna (DEC-59, DEC-75, DEC-76). Spec §5.1, §5.3 y §5.6; ADR-003 §7 y §8.
// El detector se prueba con sabotajes en tablas y valores por defecto malos, dentro de una transacción que se revierte.

const PRIV_DML = ['DELETE', 'INSERT', 'SELECT', 'UPDATE'];

/**
 * LISTA CERRADA de privilegios sobre el esquema migrado de pruebas (spec §5.6 y la sonda del 0.7). Escrita aquí a propósito:
 * si una migración concede de más (o de menos), el test lo dice. Las demás tablas del núcleo se añaden al crearse.
 *
 * @return array<string, array<string, list<string>>>
 */
function closedPrivilegeList(): array
{
    $queue = ['horarios_app' => PRIV_DML, 'horarios_platform' => ['DELETE', 'SELECT']];
    $list = [
        'jobs' => $queue,
        'job_batches' => $queue,
        'failed_jobs' => ['horarios_app' => ['INSERT'], 'horarios_platform' => ['DELETE', 'SELECT']],
        'migrations' => ['horarios_app' => ['SELECT'], 'horarios_platform' => ['SELECT']],
        'jobs_id_seq' => ['horarios_app' => ['USAGE']],
        'failed_jobs_id_seq' => ['horarios_app' => ['USAGE']],
        // Raíz: privilegios de tabla solo de lectura para la aplicación y el resto por columna; nadie usa su secuencia.
        'organizations' => ['horarios_app' => ['SELECT']],
        'organizations.id' => ['horarios_platform' => ['SELECT'], 'horarios_resolver' => ['SELECT']],
        'organizations.status' => ['horarios_platform' => ['SELECT']],
        'organizations.public_id' => ['horarios_resolver' => ['SELECT']],
        'organizations.name' => ['horarios_app' => ['UPDATE']],
        'organizations.default_locale' => ['horarios_app' => ['UPDATE']],
        'organizations.updated_at' => ['horarios_app' => ['UPDATE']],
        // Núcleo (spec §5.1): UPDATE por columna, nunca id, public_id, organization_id ni created_at (branches, tampoco code).
        'branches' => ['horarios_app' => ['INSERT', 'SELECT']],
        'branches_id_seq' => ['horarios_app' => ['USAGE']],
        'people' => ['horarios_app' => ['INSERT', 'SELECT']],
        'people_id_seq' => ['horarios_app' => ['USAGE']],
        'users' => ['horarios_app' => ['INSERT', 'SELECT']],
        'users_id_seq' => ['horarios_app' => ['USAGE']],
        'user_identities' => ['horarios_app' => ['DELETE', 'INSERT', 'SELECT']],
        'user_identities_id_seq' => ['horarios_app' => ['USAGE']],
        'roles' => ['horarios_app' => ['INSERT', 'SELECT']],
        'roles_id_seq' => ['horarios_app' => ['USAGE']],
        'role_permissions' => ['horarios_app' => ['DELETE', 'INSERT', 'SELECT']],
        'role_permissions_id_seq' => ['horarios_app' => ['USAGE']],
        'role_assignments' => ['horarios_app' => ['DELETE', 'INSERT', 'SELECT']],
        'role_assignments_id_seq' => ['horarios_app' => ['USAGE']],
        // Suscripciones (DEC-70, DEC-76): la plataforma da de alta (con la secuencia) y la organización solo activa.
        'module_subscriptions' => ['horarios_app' => ['SELECT'], 'horarios_platform' => ['INSERT']],
        'module_subscriptions_id_seq' => ['horarios_platform' => ['USAGE']],
        // Auditoría (DEC-51): solo anexar, en el padre y en CADA partición, por su nombre.
        // Desde el 0.9 (DEC-116, issue #91) el INSERT es por columna, sin `id` ni `created_at` (ver más abajo).
        'audit_logs' => ['horarios_app' => ['SELECT']],
        'audit_logs_2026' => ['horarios_app' => ['SELECT']],
        'audit_logs_2027' => ['horarios_app' => ['SELECT']],
        'audit_logs_2028' => ['horarios_app' => ['SELECT']],
        'audit_logs_id_seq' => ['horarios_app' => ['USAGE']],
        // Rastro de plataforma (0.9, DEC-111 y 116): solo INSERT POR COLUMNA de la plataforma (más abajo); ningún rol de la
        // aplicación lee, corrige, borra ni vacía la tabla, y nadie usa su secuencia (una identidad no lo exige).
        // Catálogos compartidos: solo lectura y nadie usa sus secuencias.
        'modules' => ['horarios_app' => ['SELECT']],
        'permissions' => ['horarios_app' => ['SELECT']],
        'role_templates' => ['horarios_app' => ['SELECT']],
        'role_template_permissions' => ['horarios_app' => ['SELECT']],
    ];
    foreach (['name', 'country_code', 'region_code', 'municipality_code', 'timezone', 'deleted_at', 'updated_at'] as $column) {
        $list["branches.{$column}"] = ['horarios_app' => ['UPDATE']];
    }
    foreach (['given_name', 'family_name', 'deleted_at', 'updated_at'] as $column) {
        $list["people.{$column}"] = ['horarios_app' => ['UPDATE']];
    }
    foreach (['email', 'email_normalized', 'status', 'locale', 'updated_at'] as $column) {
        $list["users.{$column}"] = ['horarios_app' => ['UPDATE']];
    }
    foreach (['linked_at', 'updated_at'] as $column) {
        $list["user_identities.{$column}"] = ['horarios_app' => ['UPDATE']];
    }
    foreach (['system_key', 'name_key', 'name', 'deleted_at', 'updated_at'] as $column) {
        $list["roles.{$column}"] = ['horarios_app' => ['UPDATE']];
    }
    foreach (['role_id', 'permission_id', 'scope', 'updated_at'] as $column) {
        $list["role_permissions.{$column}"] = ['horarios_app' => ['UPDATE']];
    }
    foreach (['enabled', 'enabled_changed_at', 'updated_at'] as $column) {
        $list["module_subscriptions.{$column}"] = ['horarios_app' => ['UPDATE']];
    }
    foreach (['audit_logs', 'audit_logs_2026', 'audit_logs_2027', 'audit_logs_2028'] as $table) {
        foreach (['organization_id', 'occurred_at', 'actor_type', 'actor_user_id', 'event', 'auditable_type', 'auditable_id', 'changes', 'context', 'request_id'] as $column) {
            $list["{$table}.{$column}"] = ['horarios_app' => ['INSERT']];
        }
    }
    foreach (['occurred_at', 'actor_type', 'actor_os_user', 'actor_host', 'event', 'affected_organization_id', 'context', 'request_id'] as $column) {
        $list["platform_audit_logs.{$column}"] = ['horarios_platform' => ['INSERT']];
    }
    // Fixtures auditables del 0.9 (solo tests): DML completo para la aplicación.
    foreach (['audit_probe_items', 'audit_probe_lines'] as $probe) {
        $list[$probe] = ['horarios_app' => PRIV_DML];
        $list["{$probe}_id_seq"] = ['horarios_app' => ['USAGE']];
    }
    // Tabla del *fixture* dorado ZFIX generada por `make:module` (spec 0.10, REQ-CORE-904): exactamente SELECT e INSERT.
    $list['zfix_things'] = ['horarios_app' => ['SELECT', 'INSERT']];
    $list['zfix_things_id_seq'] = ['horarios_app' => ['USAGE']];
    // Sonda del 0.7 (DEC-74): la plataforma traduce y enumera con ella (DEC-23), así que ambos roles tienen el DML completo.
    foreach (['probe_organizations', 'probe_parents', 'probe_children', 'probe_parent_links'] as $probe) {
        $list[$probe] = ['horarios_app' => PRIV_DML, 'horarios_platform' => PRIV_DML];
        $list["{$probe}_id_seq"] = ['horarios_app' => ['USAGE'], 'horarios_platform' => ['USAGE']];
    }

    return $list;
}

it('REQ-CORE-061 · los privilegios de horarios_app, horarios_platform y horarios_resolver sobre todas las tablas, secuencias y columnas coinciden con la lista cerrada', function () {
    expect(RlsCatalog::privilegeViolations(closedPrivilegeList()))->toBe([]);
});

it('REQ-CORE-061 · el detector de privilegios rechaza una concesión de más a cualquier rol o a PUBLIC, y una que falte', function (string $grant, string $needle) {
    ProbeData::ownerSandbox(function () use ($grant, $needle) {
        DB::statement($grant);

        $violations = RlsCatalog::privilegeViolations(closedPrivilegeList(), 'pgsql_owner');
        expect(implode(' ', $violations))->toContain($needle);
    });
})->with([
    'resolutor lee una tabla' => ['grant select on probe_parents to horarios_resolver', 'horarios_resolver'],
    'resolutor lee una columna' => ['grant select (id, public_id) on probe_organizations to horarios_resolver', 'probe_organizations.id'],
    'plataforma inserta en colas' => ['grant insert on jobs to horarios_platform', 'jobs: horarios_platform'],
    'aplicación lee failed_jobs' => ['grant select on failed_jobs to horarios_app', 'failed_jobs: horarios_app'],
    'aplicación con TRUNCATE' => ['grant truncate on probe_parents to horarios_app', 'probe_parents: horarios_app'],
    'PUBLIC lee migrations' => ['grant select on migrations to public', 'migrations: PUBLIC'],
    'plataforma con la secuencia de colas' => ['grant usage on sequence jobs_id_seq to horarios_platform', 'jobs_id_seq: horarios_platform'],
    'resolutor con una secuencia' => ['grant usage on sequence probe_parents_id_seq to horarios_resolver', 'probe_parents_id_seq: horarios_resolver'],
    'falta algo esperado' => ['revoke delete on jobs from horarios_platform', 'jobs: horarios_platform'],
    'aplicación cambia el estado' => ['grant update (status) on organizations to horarios_app', 'organizations.status: horarios_app'],
    'aplicación inserta organizaciones' => ['grant insert on organizations to horarios_app', 'organizations: horarios_app'],
    'resolutor lee el nombre' => ['grant select (name) on organizations to horarios_resolver', 'organizations.name: horarios_resolver'],
    'plataforma lee toda la raíz' => ['grant select on organizations to horarios_platform', 'organizations: horarios_platform'],
    'aplicación cambia el código de un branch' => ['grant update (code) on branches to horarios_app', 'branches.code: horarios_app'],
    'aplicación borra branches' => ['grant delete on branches to horarios_app', 'branches: horarios_app'],
    'aplicación borra personas' => ['grant delete on people to horarios_app', 'people: horarios_app'],
    'aplicación cambia el id de un branch' => ['grant update (id) on branches to horarios_app', 'branches.id: horarios_app'],
    'aplicación cambia el alta de una persona' => ['grant update (created_at) on people to horarios_app', 'people.created_at: horarios_app'],
    'aplicación actualiza toda la tabla de personas' => ['grant update on people to horarios_app', 'people: horarios_app'],
    'plataforma lee personas' => ['grant select on people to horarios_platform', 'people: horarios_platform'],
    'aplicación actualiza toda la tabla de usuarios' => ['grant update on users to horarios_app', 'users: horarios_app'],
    'aplicación cambia el public_id de un usuario' => ['grant update (public_id) on users to horarios_app', 'users.public_id: horarios_app'],
    'aplicación cambia la organización de una identidad' => ['grant update (organization_id) on user_identities to horarios_app', 'user_identities.organization_id: horarios_app'],
    'aplicación borra usuarios' => ['grant delete on users to horarios_app', 'users: horarios_app'],
    'plataforma lee usuarios' => ['grant select on users to horarios_platform', 'users: horarios_platform'],
    'resolutor lee identidades' => ['grant select on user_identities to horarios_resolver', 'user_identities: horarios_resolver'],
    'aplicación escribe el catálogo de módulos' => ['grant insert on modules to horarios_app', 'modules: horarios_app'],
    'aplicación escribe el catálogo de permisos' => ['grant update on permissions to horarios_app', 'permissions: horarios_app'],
    'aplicación borra plantillas' => ['grant delete on role_templates to horarios_app', 'role_templates: horarios_app'],
    'aplicación amplía una plantilla' => ['grant insert on role_template_permissions to horarios_app', 'role_template_permissions: horarios_app'],
    // DEC-91: los vínculos de identidad son inmutables.
    'aplicación reapunta un usuario a otra persona' => ['grant update (person_id) on users to horarios_app', 'users.person_id: horarios_app'],
    'aplicación reapunta una identidad a otro usuario' => ['grant update (user_id) on user_identities to horarios_app', 'user_identities.user_id: horarios_app'],
    'aplicación cambia el proveedor de una identidad' => ['grant update (provider) on user_identities to horarios_app', 'user_identities.provider: horarios_app'],
    'aplicación cambia el tid de una identidad' => ['grant update (entra_tenant_id) on user_identities to horarios_app', 'user_identities.entra_tenant_id: horarios_app'],
    'aplicación cambia el oid de una identidad' => ['grant update (entra_object_id) on user_identities to horarios_app', 'user_identities.entra_object_id: horarios_app'],
    'aplicación borra roles' => ['grant delete on roles to horarios_app', 'roles: horarios_app'],
    'aplicación actualiza toda la tabla de roles' => ['grant update on roles to horarios_app', 'roles: horarios_app'],
    'aplicación cambia el public_id de un rol' => ['grant update (public_id) on roles to horarios_app', 'roles.public_id: horarios_app'],
    'aplicación cambia la organización de una concesión' => ['grant update (organization_id) on role_permissions to horarios_app', 'role_permissions.organization_id: horarios_app'],
    'aplicación actualiza asignaciones' => ['grant update on role_assignments to horarios_app', 'role_assignments: horarios_app'],
    'aplicación cambia el ancla de una asignación' => ['grant update (anchor_type) on role_assignments to horarios_app', 'role_assignments.anchor_type: horarios_app'],
    'plataforma lee roles' => ['grant select on roles to horarios_platform', 'roles: horarios_platform'],
    'plataforma asigna roles' => ['grant insert on role_assignments to horarios_platform', 'role_assignments: horarios_platform'],
    'resolutor lee concesiones' => ['grant select on role_permissions to horarios_resolver', 'role_permissions: horarios_resolver'],
    'aplicación da de alta suscripciones' => ['grant insert on module_subscriptions to horarios_app', 'module_subscriptions: horarios_app'],
    'aplicación cambia el módulo de una suscripción' => ['grant update (module_id) on module_subscriptions to horarios_app', 'module_subscriptions.module_id: horarios_app'],
    'plataforma lee suscripciones' => ['grant select on module_subscriptions to horarios_platform', 'module_subscriptions: horarios_platform'],
    'plataforma sin la secuencia de suscripciones' => ['revoke usage on sequence module_subscriptions_id_seq from horarios_platform', 'module_subscriptions_id_seq: horarios_platform'],
    'plataforma con otra secuencia del núcleo' => ['grant usage on sequence audit_logs_id_seq to horarios_platform', 'audit_logs_id_seq: horarios_platform'],
    'aplicación actualiza la auditoría' => ['grant update on audit_logs to horarios_app', 'audit_logs: horarios_app'],
    'aplicación borra de una partición' => ['grant delete on audit_logs_2027 to horarios_app', 'audit_logs_2027: horarios_app'],
    'aplicación corrige una columna de una partición' => ['grant update (changes) on audit_logs_2026 to horarios_app', 'audit_logs_2026.changes: horarios_app'],
    'partición sin privilegios' => ['revoke select, insert on audit_logs_2028 from horarios_app', 'audit_logs_2028: horarios_app'],
    'plataforma lee la auditoría' => ['grant select on audit_logs to horarios_platform', 'audit_logs: horarios_platform'],
    // REQ-CORE-093 (entrega 3): el rastro de plataforma es de solo anexar por columna.
    'plataforma lee el rastro de plataforma' => ['grant select on platform_audit_logs to horarios_platform', 'platform_audit_logs: horarios_platform'],
    'plataforma borra del rastro de plataforma' => ['grant delete on platform_audit_logs to horarios_platform', 'platform_audit_logs: horarios_platform'],
    'plataforma corrige una columna del rastro' => ['grant update (event) on platform_audit_logs to horarios_platform', 'platform_audit_logs.event: horarios_platform'],
    'plataforma fija created_at en el rastro' => ['grant insert (created_at) on platform_audit_logs to horarios_platform', 'platform_audit_logs.created_at: horarios_platform'],
    'plataforma fija id en el rastro' => ['grant insert (id) on platform_audit_logs to horarios_platform', 'platform_audit_logs.id: horarios_platform'],
    'aplicación inserta en el rastro de plataforma' => ['grant insert on platform_audit_logs to horarios_app', 'platform_audit_logs: horarios_app'],
    'resolutor lee el rastro de plataforma' => ['grant select on platform_audit_logs to horarios_resolver', 'platform_audit_logs: horarios_resolver'],
    'plataforma con la secuencia del rastro' => ['grant usage on sequence platform_audit_logs_id_seq to horarios_platform', 'platform_audit_logs_id_seq: horarios_platform'],
]);

it('REQ-CORE-061 · el detector de privilegios rechaza una tabla nueva sin concesión explícita a un rol que no debe tenerla y detecta la que PUBLIC hereda', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create table priv_new (id bigint primary key)');
        // Una tabla nueva, sin GRANT, no da nada a ningún rol de la aplicación: la lista cerrada la acepta como «sin nada».
        expect(RlsCatalog::privilegeViolations(closedPrivilegeList(), 'pgsql_owner'))->toBe([]);

        DB::statement('grant select on priv_new to horarios_app');
        expect(implode(' ', RlsCatalog::privilegeViolations(closedPrivilegeList(), 'pgsql_owner')))->toContain('priv_new: horarios_app');
    });
});

it('REQ-CORE-061 · EXECUTE sobre app.current_organization_id() es solo de horarios_app y horarios_platform: ni PUBLIC ni horarios_resolver (DEC-88)', function () {
    $closed = ['app.current_organization_id()' => ['horarios_app', 'horarios_platform']];
    expect(RlsCatalog::functionViolations($closed))->toBe([]);

    // No es un verde vacío: la función existe y la usa la política de toda tabla de organización.
    expect(DB::selectOne("select count(*) as n from pg_proc where proname = 'current_organization_id' and pronamespace = 'app'::regnamespace")->n)->toBe(1)
        ->and(DB::selectOne("select has_function_privilege('horarios_app', 'app.current_organization_id()', 'EXECUTE') as ok")->ok)->toBeTrue()
        ->and(DB::selectOne("select has_function_privilege('horarios_platform', 'app.current_organization_id()', 'EXECUTE') as ok")->ok)->toBeTrue()
        ->and(DB::selectOne("select has_function_privilege('horarios_resolver', 'app.current_organization_id()', 'EXECUTE') as ok")->ok)->toBeFalse();
});

it('REQ-CORE-061 · el detector de EXECUTE rechaza devolver EXECUTE a PUBLIC, concederlo al resolutor o a otra función nueva', function (string $statement, string $needle) {
    ProbeData::ownerSandbox(function () use ($statement, $needle) {
        DB::unprepared($statement);

        $violations = RlsCatalog::functionViolations(['app.current_organization_id()' => ['horarios_app', 'horarios_platform']], 'pgsql_owner');
        expect(implode(' ', $violations))->toContain($needle);
    });
})->with([
    'PUBLIC en la función de contexto' => ['grant execute on function app.current_organization_id() to public', 'PUBLIC'],
    'resolutor en la función de contexto' => ['grant execute on function app.current_organization_id() to horarios_resolver', 'horarios_resolver'],
    'falta el de la aplicación' => ['revoke execute on function app.current_organization_id() from horarios_app', 'horarios_app'],
    // Una función nueva, sin REVOKE: con los valores por defecto del script nace sin PUBLIC; si alguien los quita, aparece.
    'función nueva ejecutable por PUBLIC' => ['create function public.priv_fn() returns int language sql as $$ select 1 $$; grant execute on function public.priv_fn() to public', 'priv_fn'],
]);

it('REQ-CORE-061 · una función nueva de horarios_owner nace SIN EXECUTE para PUBLIC por los valores por defecto del script (DEC-88)', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create function public.priv_born() returns int language sql as $$ select 1 $$');

        expect(DB::selectOne("select has_function_privilege('horarios_app', 'public.priv_born()', 'EXECUTE') as ok")->ok)->toBeFalse()
            ->and(DB::selectOne("select has_function_privilege('horarios_resolver', 'public.priv_born()', 'EXECUTE') as ok")->ok)->toBeFalse()
            ->and(RlsCatalog::functionViolations(['app.current_organization_id()' => ['horarios_app', 'horarios_platform']], 'pgsql_owner'))->toBe([]);
    });
});

it('REQ-CORE-061 · pg_default_acl no concede nada a horarios_app, horarios_platform, horarios_resolver ni PUBLIC (salvo la autoconcesión al propietario) y retira EXECUTE de PUBLIC en las funciones de owner y platform', function () {
    expect(RlsCatalog::defaultAclViolations())->toBe([]);

    // No es un verde vacío: la entrada de funciones existe para los dos propietarios.
    $owners = array_column(DB::select("select pg_get_userbyid(defaclrole) as owner from pg_default_acl where defaclobjtype = 'f' and defaclnamespace = 0"), 'owner');
    expect($owners)->toContain('horarios_owner', 'horarios_platform');
});

it('REQ-CORE-061 · el detector de pg_default_acl rechaza los valores por defecto antiguos y la entrada de funciones que falta', function (string $statement, string $needle) {
    ProbeData::ownerSandbox(function () use ($statement, $needle) {
        DB::statement($statement);

        expect(implode(' ', RlsCatalog::defaultAclViolations('pgsql_owner')))->toContain($needle);
    });
})->with([
    'tablas para la aplicación' => ['alter default privileges for role horarios_owner in schema public grant select, insert, update, delete on tables to horarios_app', 'horarios_app'],
    'tablas para la plataforma' => ['alter default privileges for role horarios_owner in schema public grant select on tables to horarios_platform', 'horarios_platform'],
    'secuencias para el resolutor' => ['alter default privileges for role horarios_owner in schema public grant usage on sequences to horarios_resolver', 'horarios_resolver'],
    'tablas para PUBLIC' => ['alter default privileges for role horarios_owner in schema public grant select on tables to public', 'PUBLIC'],
    'funciones para PUBLIC (se pierde el REVOKE)' => ['alter default privileges for role horarios_owner grant execute on functions to public', 'falta ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner'],
    'funciones para la aplicación' => ['alter default privileges for role horarios_owner grant execute on functions to horarios_app', 'horarios_app'],
]);

it('REQ-CORE-061 · la autoconcesión al propietario no cuenta, y cualquier otra entrada de horarios_platform sí (control del detector con filas inyectadas)', function () {
    $row = fn (string $owner, string $grantee, string $type = 'f', string $schema = '-', string $privilege = 'EXECUTE'): object => (object) compact('owner', 'type', 'schema', 'grantee', 'privilege');

    $clean = [$row('horarios_owner', 'horarios_owner'), $row('horarios_platform', 'horarios_platform')];
    expect(RlsCatalog::defaultAclViolations(null, $clean))->toBe([]);

    // La autoconcesión de tablas del propietario tampoco es una concesión a otro rol.
    expect(RlsCatalog::defaultAclViolations(null, [...$clean, $row('horarios_owner', 'horarios_owner', 'r', 'public', 'SELECT')]))->toBe([]);

    foreach ([
        $row('horarios_platform', 'horarios_app'),                     // platform concede EXECUTE a la aplicación
        $row('horarios_platform', 'PUBLIC'),                           // o a PUBLIC
        $row('horarios_platform', 'horarios_resolver'),                // o al resolutor
        $row('horarios_owner', 'horarios_platform', 'r', 'public', 'SELECT'),   // owner da tablas a la plataforma
    ] as $offender) {
        expect(RlsCatalog::defaultAclViolations(null, [...$clean, $offender]))->toHaveCount(1);
    }

    // Sin la entrada de funciones de horarios_platform (se perdió el REVOKE), también falla.
    expect(implode(' ', RlsCatalog::defaultAclViolations(null, [$row('horarios_owner', 'horarios_owner')])))->toContain('FOR ROLE horarios_platform');
});

it('REQ-CORE-061 · la migración de privilegios de colas deja exactamente el inventario de la spec §5.6 y su reversión devuelve el estado anterior', function () {
    $file = base_path('database/migrations/2026_12_05_000001_grant_explicit_queue_table_privileges.php');
    $migration = require $file;

    ProbeData::ownerSandbox(function () use ($migration) {
        $closed = closedPrivilegeList();
        expect(RlsCatalog::privilegeViolations($closed, 'pgsql_owner'))->toBe([]);

        // Reversión: vuelve el SELECT sobre las secuencias que dejaban los valores por defecto (estado previo, sin tocar las tablas).
        $migration->down();
        $afterDown = RlsCatalog::privilegeViolations($closed, 'pgsql_owner');
        expect(implode(' ', $afterDown))->toContain('jobs_id_seq: horarios_platform')->toContain('migrations_id_seq: horarios_app');

        // Idempotente y reafirma: tras `up()` (incluso repetido) vuelve a la lista cerrada.
        $migration->up();
        $migration->up();
        expect(RlsCatalog::privilegeViolations($closed, 'pgsql_owner'))->toBe([]);
    });
});

it('REQ-CORE-061 · la migración de privilegios de colas repara una base donde faltan o sobran privilegios (reafirma, no solo concede)', function () {
    $migration = require base_path('database/migrations/2026_12_05_000001_grant_explicit_queue_table_privileges.php');

    ProbeData::ownerSandbox(function () use ($migration) {
        DB::statement('revoke all on jobs, job_batches, failed_jobs, migrations from horarios_app, horarios_platform');   // base nueva, sin valores por defecto
        DB::statement('grant insert, update on jobs to horarios_platform');                                                // y un exceso heredado
        DB::statement('grant select on failed_jobs to horarios_app');

        $migration->up();

        expect(RlsCatalog::privilegeViolations(closedPrivilegeList(), 'pgsql_owner'))->toBe([]);
    });
});

it('REQ-CORE-061 · horarios_resolver: LOGIN y BYPASSRLS, sin SUPERUSER, CREATEROLE, CREATEDB ni REPLICATION, no es propietario de nada ni miembro de ningún rol', function () {
    $role = DB::selectOne(
        'select rolsuper, rolbypassrls, rolcreaterole, rolcreatedb, rolcanlogin, rolreplication, rolinherit from pg_roles where rolname = ?',
        ['horarios_resolver'],
    );
    expect($role->rolcanlogin)->toBeTrue()
        ->and($role->rolbypassrls)->toBeTrue()
        ->and($role->rolsuper)->toBeFalse()
        ->and($role->rolcreaterole)->toBeFalse()
        ->and($role->rolcreatedb)->toBeFalse()
        ->and($role->rolreplication)->toBeFalse();

    expect(DB::selectOne("select count(*) as n from pg_class where relowner = 'horarios_resolver'::regrole")->n)->toBe(0)
        ->and(DB::selectOne("select count(*) as n from pg_proc where proowner = 'horarios_resolver'::regrole")->n)->toBe(0)
        ->and(DB::selectOne("select count(*) as n from pg_namespace where nspowner = 'horarios_resolver'::regrole")->n)->toBe(0)
        ->and(DB::selectOne("select count(*) as n from pg_auth_members where member = 'horarios_resolver'::regrole")->n)->toBe(0);
});

it('REQ-CORE-061 · horarios_resolver: CONNECT a la base y USAGE de public, sin USAGE del esquema app ni CREATE ni TEMPORARY, y sin privilegios por defecto', function () {
    $has = fn (string $sql): bool => DB::selectOne("select {$sql} as ok")->ok;

    expect($has("has_database_privilege('horarios_resolver', current_database(), 'CONNECT')"))->toBeTrue()
        ->and($has("has_database_privilege('horarios_resolver', current_database(), 'TEMPORARY')"))->toBeFalse()
        ->and($has("has_database_privilege('horarios_resolver', current_database(), 'CREATE')"))->toBeFalse()
        ->and($has("has_schema_privilege('horarios_resolver', 'public', 'USAGE')"))->toBeTrue()
        ->and($has("has_schema_privilege('horarios_resolver', 'public', 'CREATE')"))->toBeFalse()
        ->and($has("has_schema_privilege('horarios_resolver', 'app', 'USAGE')"))->toBeFalse()
        ->and($has("has_schema_privilege('horarios_resolver', 'app', 'CREATE')"))->toBeFalse();
});

it('REQ-CORE-061 · la conexión pgsql_resolver entra como horarios_resolver con BYPASSRLS, no es la de la API ni la del worker y no tiene url', function () {
    expect(config('database.connections.pgsql_resolver.username'))->toBe('horarios_resolver')
        ->and(config('database.connections.pgsql_resolver.url'))->toBeNull()
        ->and(config('database.default'))->not->toBe('pgsql_resolver');
    foreach (['queue.connections.database.connection', 'queue.failed.database', 'queue.batching.database'] as $key) {
        expect(config($key))->not->toBe('pgsql_resolver', "{$key} no puede apuntar al resolutor");
    }

    $resolver = DB::connection('pgsql_resolver');
    $me = $resolver->selectOne('select current_user as u, (select rolbypassrls from pg_roles where rolname = current_user) as bypass, (select rolsuper from pg_roles where rolname = current_user) as su');
    expect($me->u)->toBe('horarios_resolver')->and($me->bypass)->toBeTrue()->and($me->su)->toBeFalse();
});

it('REQ-CORE-061 · horarios_resolver no lee ninguna tabla de sonda ni del framework ni llama a la función de contexto (PostgreSQL lo rechaza)', function (string $sql) {
    $state = null;
    try {
        DB::connection('pgsql_resolver')->select($sql);
    } catch (QueryException $e) {
        $state = $e->errorInfo[0];
    }
    expect($state)->toBe('42501');   // insufficient_privilege
})->with([
    'sonda: toda la fila de la raíz' => ['select * from probe_organizations'],
    'sonda: una columna de la raíz' => ['select id from probe_organizations'],
    'sonda: tabla de organización' => ['select count(*) from probe_parents'],
    'colas' => ['select count(*) from jobs'],
    'migraciones' => ['select count(*) from migrations'],
    'función de contexto' => ['select app.current_organization_id()'],
    'secuencia' => ["select nextval('probe_parents_id_seq')"],
]);

it('REQ-CORE-061 · horarios_app y horarios_platform ejecutan la función de contexto con su EXECUTE explícito (sin depender de PUBLIC)', function () {
    expect(DB::selectOne('select app.current_organization_id() as id')->id)->toBeNull()
        ->and(DB::connection('pgsql_platform')->selectOne('select app.current_organization_id() as id')->id)->toBeNull();
});

it('REQ-CORE-061 · una tabla de sonda escrita a mano sin GRANT es inaccesible para horarios_app (falla en cerrado, DEC-86)', function () {
    $hasPrivilege = false;
    ProbeData::ownerSandbox(function () use (&$hasPrivilege) {
        DB::statement('create table priv_hand (id bigint primary key, note text)');
        $hasPrivilege = DB::selectOne("select has_table_privilege('horarios_app', 'priv_hand', 'SELECT') as ok")->ok
            || DB::selectOne("select has_table_privilege('horarios_platform', 'priv_hand', 'SELECT') as ok")->ok
            || DB::selectOne("select has_table_privilege('horarios_resolver', 'priv_hand', 'SELECT') as ok")->ok;
    });
    expect($hasPrivilege)->toBeFalse();
});

it('REQ-CORE-061 · horarios_resolver tiene tope de sentencia, de transacción ociosa y de conexiones (init-roles.sh)', function () {
    $role = DB::selectOne("select coalesce(rolconfig::text, '{}') as config, rolconnlimit from pg_roles where rolname = 'horarios_resolver'");

    expect($role->config)->toContain('statement_timeout=30s')->toContain('idle_in_transaction_session_timeout=1min')
        ->and($role->rolconnlimit)->toBe(10)
        ->and(DB::connection('pgsql_resolver')->selectOne('show statement_timeout')->statement_timeout)->toBe('30s');
});

it('REQ-CORE-061 · ningún rol de la aplicación puede conectarse a las bases de mantenimiento postgres y template1', function (string $database) {
    foreach (['horarios_owner', 'horarios_app', 'horarios_platform', 'horarios_resolver'] as $role) {
        expect(DB::selectOne('select has_database_privilege(?, ?, ?) as ok', [$role, $database, 'CONNECT'])->ok)->toBeFalse("{$role} en {$database}");
    }
})->with(['postgres', 'template1']);
