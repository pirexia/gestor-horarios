<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.9 (entrega 3) · Rastro de plataforma `platform_audit_logs` (INV-003, INV-001, INV-015). REQ-CORE-093 y la parte de
// plataforma de REQ-CORE-057. Spec 0.9 §6.2; DEC-111, 115 y 116; ADR-004 §10 y §11.
// Los tests leen y vacían como `horarios_owner`: ningún rol de la aplicación lee esta tabla.

const PAL_TABLE = 'platform_audit_logs';
const PAL_INSERT_COLUMNS = ['occurred_at', 'actor_type', 'actor_os_user', 'actor_host', 'event', 'affected_organization_id', 'context', 'request_id'];

/** @param  array<string, mixed>  $overrides */
function platformAuditRow(array $overrides = []): array
{
    return $overrides + [
        'occurred_at' => '2026-12-09 10:00:00+00', 'actor_type' => 'consola', 'actor_os_user' => 'operador', 'actor_host' => 'host-ficticio',
        'event' => 'queue.purge_started', 'affected_organization_id' => ProbeData::ORG_A, 'context' => '{"origin":"console"}', 'request_id' => null,
    ];
}

/** SQLSTATE de un `INSERT` con la conexión dada, o `ok`. La fila que entra se vacía al terminar. */
function platformInsertState(string $connection, array $row): string
{
    try {
        return CoreData::state(fn () => DB::connection($connection)->table(PAL_TABLE)->insert($row), $connection);
    } finally {
        DB::connection('pgsql_owner')->statement('truncate '.PAL_TABLE);
    }
}

/** @return list<string> privilegios de tabla que tiene el rol, de la lista de PostgreSQL */
function platformTablePrivileges(string $role): array
{
    return array_values(array_filter(
        ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'],
        fn (string $privilege): bool => DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, PAL_TABLE, $privilege])->ok,
    ));
}

it('REQ-CORE-093 · INV-003 · platform_audit_logs existe, es compartida con la categoría plataforma y no lleva organization_id ni RLS', function () {
    expect(config('organizations.shared_tables')[PAL_TABLE] ?? null)->toBe('plataforma');

    $columns = array_column(DB::select(
        "select attname from pg_attribute where attrelid = 'platform_audit_logs'::regclass and attnum > 0 and not attisdropped order by attnum",
    ), 'attname');
    expect($columns)->toBe(['id', ...PAL_INSERT_COLUMNS, 'created_at'])
        ->and(DB::selectOne("select relrowsecurity as rls from pg_class where oid = 'platform_audit_logs'::regclass")->rls)->toBeFalse()
        // Sin clave foránea: el rastro sobrevive a la purga de la organización afectada.
        ->and(DB::selectOne("select count(*) as n from pg_constraint where conrelid = 'platform_audit_logs'::regclass and contype = 'f'")->n)->toBe(0)
        ->and(RlsCatalog::violations()['shared'])->toBe([]);
});

it('REQ-CORE-093 · REQ-CORE-066 · el catálogo de tipos recorre esta categoría: sus columnas son text, bigint, timestamptz y jsonb', function () {
    $types = array_column(DB::select(
        "select a.attname, format_type(a.atttypid, a.atttypmod) as type from pg_attribute a where a.attrelid = 'platform_audit_logs'::regclass and a.attnum > 0 and not a.attisdropped",
    ), 'type', 'attname');

    expect(array_values(array_unique($types)))->toEqualCanonicalizing(['bigint', 'text', 'timestamp with time zone', 'jsonb'])
        ->and(RlsCatalog::violations()['types'])->toBe([]);
});

it('REQ-CORE-093 · REQ-CORE-057 · horarios_platform solo tiene INSERT por columna (sin id ni created_at) y nada más; la aplicación y el resolutor, nada', function () {
    // Ninguna tabla: solo columnas.
    expect(platformTablePrivileges('horarios_platform'))->toBe([])
        ->and(platformTablePrivileges('horarios_app'))->toBe([])
        ->and(platformTablePrivileges('horarios_resolver'))->toBe([]);

    $columnPrivileges = static fn (string $role, string $privilege): array => array_column(DB::select(
        "select attname from pg_attribute where attrelid = 'platform_audit_logs'::regclass and attnum > 0 and not attisdropped
         and has_column_privilege(?, attrelid, attnum, ?) order by attname",
        [$role, $privilege],
    ), 'attname');

    $expected = PAL_INSERT_COLUMNS;
    sort($expected);
    expect($columnPrivileges('horarios_platform', 'INSERT'))->toBe($expected);
    foreach (['horarios_platform', 'horarios_app', 'horarios_resolver'] as $role) {
        foreach (['SELECT', 'UPDATE', 'REFERENCES'] as $privilege) {
            expect($columnPrivileges($role, $privilege))->toBe([], "{$role} {$privilege}");
        }
    }
    foreach (['horarios_app', 'horarios_resolver'] as $role) {
        expect($columnPrivileges($role, 'INSERT'))->toBe([], $role);
    }
    // Una identidad no exige USAGE de su secuencia para insertar, y nadie la usa por otra vía.
    foreach (['horarios_platform', 'horarios_app', 'horarios_resolver'] as $role) {
        expect(DB::selectOne("select has_sequence_privilege(?, 'platform_audit_logs_id_seq', 'USAGE') as ok", [$role])->ok)->toBeFalse($role);
    }
});

it('REQ-CORE-093 · la plataforma anexa sin USAGE de la secuencia; nadie lee, corrige, borra ni vacía el rastro', function () {
    expect(platformInsertState('pgsql_platform', platformAuditRow()))->toBe('ok');

    foreach (['pgsql_platform', 'pgsql', 'pgsql_resolver'] as $connection) {
        DB::connection('pgsql_owner')->table(PAL_TABLE)->insert(platformAuditRow());
        $state = static fn (Closure $operation): string => CoreData::state(fn () => $operation(DB::connection($connection)), $connection);

        expect($state(fn ($db) => $db->select('select count(*) from platform_audit_logs')))->toBe('42501', $connection)
            ->and($state(fn ($db) => $db->table(PAL_TABLE)->update(['event' => 'queue.corregido'])))->toBe('42501', $connection)
            ->and($state(fn ($db) => $db->table(PAL_TABLE)->delete()))->toBe('42501', $connection)
            ->and($state(fn ($db) => $db->statement('truncate platform_audit_logs')))->toBe('42501', $connection);
        DB::connection('pgsql_owner')->statement('truncate '.PAL_TABLE);
    }
});

it('REQ-CORE-093 · la aplicación y el resolutor no insertan en el rastro de plataforma', function (string $connection) {
    expect(platformInsertState($connection, platformAuditRow()))->toBe('42501');
})->with(['pgsql', 'pgsql_resolver']);

it('REQ-CORE-093 · REQ-CORE-057 · la plataforma no puede fijar id (ni con OVERRIDING SYSTEM VALUE) ni created_at', function (array $override) {
    $row = platformAuditRow($override);
    $columns = implode(', ', array_keys($row));
    $marks = implode(', ', array_fill(0, count($row), '?'));

    try {
        $state = CoreData::state(
            fn () => DB::connection('pgsql_platform')->statement("insert into platform_audit_logs ({$columns}) overriding system value values ({$marks})", array_values($row)),
            'pgsql_platform',
        );
    } finally {
        DB::connection('pgsql_owner')->statement('truncate '.PAL_TABLE);
    }

    expect($state)->toBe('42501');
})->with([
    'id explícito' => [['id' => 99]],
    'created_at explícito' => [['created_at' => '2000-01-01 00:00:00+00']],
]);

it('REQ-CORE-093 · REQ-CORE-057 · created_at lo fija el disparador, incluso para el propietario que sí podría escribirlo', function () {
    ProbeData::ownerSandbox(function () {
        DB::table(PAL_TABLE)->insert(platformAuditRow(['created_at' => '2000-01-01 00:00:00+00']));

        $row = DB::selectOne('select created_at, now() as now from platform_audit_logs');
        expect($row->created_at)->toBe($row->now);   // `now()` de la transacción: el disparador usa el mismo instante
    });
});

it('REQ-CORE-093 · INV-003 · los CHECK rechazan un actor desconocido, un evento que no es un código, un request_id que no es un ULID en minúsculas y un context que no es un objeto', function (array $override) {
    expect(platformInsertState('pgsql_platform', platformAuditRow($override)))->toBe('23514');
})->with([
    'actor usuario' => [['actor_type' => 'usuario']],
    'evento con mayúsculas' => [['event' => 'Queue.Purge']],
    'evento con texto libre' => [['event' => 'se ha purgado']],
    'evento acabado en punto' => [['event' => 'queue.']],
    'request_id del cliente' => [['request_id' => 'del-cliente']],
    'context como lista' => [['context' => '[1]']],
    'context como número' => [['context' => '1']],
]);

it('REQ-CORE-093 · admite el actor sistema, una organización que no existe (sin FK) y un registro sin organización', function () {
    expect(platformInsertState('pgsql_platform', platformAuditRow(['actor_type' => 'sistema', 'affected_organization_id' => 987654])))->toBe('ok')
        ->and(platformInsertState('pgsql_platform', platformAuditRow(['affected_organization_id' => null, 'context' => null, 'request_id' => '01k00000000000000000000000'])))->toBe('ok');
});

it('REQ-CORE-093 · el down() se niega a borrar el rastro si tiene datos almacenados y lo borra si está vacío', function () {
    ProbeData::ownerSandbox(function () {
        $migration = require base_path('database/migrations/2026_12_09_000002_create_platform_audit_logs_table.php');

        DB::table(PAL_TABLE)->insert(platformAuditRow());
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'No se borra «platform_audit_logs»')
            ->and(DB::selectOne("select to_regclass('platform_audit_logs')::text as name")->name)->toBe('platform_audit_logs');

        DB::statement('truncate platform_audit_logs');
        $migration->down();
        expect(DB::selectOne("select to_regclass('platform_audit_logs')::text as name")->name)->toBeNull();
    });
});
