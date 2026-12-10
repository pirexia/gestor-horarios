<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Tabla real `audit_logs`, solo anexar y particionada por año (INV-001, INV-003, INV-015). REQ-CORE-077 a 079.
// Spec §5.1, §7 y §9.7; DEC-51, 63, 80 y 81; ADR-003 §12.

const AL_A = OrganizationData::ORG_A;
const AL_B = OrganizationData::ORG_B;

/** Particiones que dejan creadas las migraciones: años fijos (decisión del usuario, 2026-12-08). */
const AL_PARTITIONS = ['audit_logs_2026', 'audit_logs_2027', 'audit_logs_2028'];

/** @return list<string> particiones unidas a `audit_logs`, por nombre */
function auditPartitions(?string $connection = null): array
{
    return array_column(DB::connection($connection)->select(
        "select c.relname from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'audit_logs'::regclass order by c.relname",
    ), 'relname');
}

/** Límites de una partición, leídos con la sesión en UTC para que el texto no dependa de su `TimeZone`. */
function auditPartitionBound(string $partition): ?string
{
    return DB::transaction(function () use ($partition): ?string {
        DB::statement("set local time zone 'UTC'");

        return DB::selectOne(
            "select pg_get_expr(c.relpartbound, c.oid) as bound from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'audit_logs'::regclass and c.relname = ?",
            [$partition],
        )?->bound;
    });
}

function auditYearBound(int $year): string
{
    return sprintf("FOR VALUES FROM ('%d-01-01 00:00:00+00') TO ('%d-01-01 00:00:00+00')", $year, $year + 1);
}

/** @param  array<string, mixed>  $overrides */
function auditState(array $overrides = [], string $table = 'audit_logs'): string
{
    return CoreData::state(fn () => DB::table($table)->insert(CoreData::auditLog($overrides)));
}

/**
 * Paridad de privilegios (de tabla y de columna, de cualquier beneficiario, PUBLIC incluido) entre el padre y cada
 * partición (issue #79): el acceso directo a una partición no pasa por los privilegios del padre.
 *
 * @return list<string>
 */
function auditPrivilegeParityViolations(?string $connection = null): array
{
    $acl = static fn (string $table): array => array_column(DB::connection($connection)->select(<<<'SQL'
        select case a.grantee when 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end || ' ' || a.privilege_type as entry
        from pg_class c cross join lateral aclexplode(coalesce(c.relacl, acldefault('r', c.relowner))) a
        where c.oid = ?::regclass and a.grantee <> c.relowner
        union all
        select case a.grantee when 0 then 'PUBLIC' else pg_get_userbyid(a.grantee) end || ' ' || a.privilege_type || ' (' || att.attname || ')'
        from pg_attribute att join pg_class c on c.oid = att.attrelid cross join lateral aclexplode(att.attacl) a
        where c.oid = ?::regclass and att.attacl is not null and not att.attisdropped and a.grantee <> c.relowner
        order by 1
        SQL, [$table, $table]), 'entry');

    $parent = $acl('audit_logs');
    $violations = [];
    foreach (auditPartitions($connection) as $partition) {
        if ($acl($partition) !== $parent) {
            $violations[] = "{$partition}: [".implode(', ', $acl($partition)).'] y audit_logs: ['.implode(', ', $parent).']';
        }
    }

    return $violations;
}

/**
 * Roles de la aplicación con algún privilegio para crear objetos: `CREATE` en un esquema o en la base (DEC-80).
 *
 * @return list<string>
 */
function auditCreatePrivilegeViolations(?string $connection = null): array
{
    $db = DB::connection($connection);
    $violations = [];
    foreach (RlsCatalog::APP_ROLES as $role) {
        foreach (['public', 'app'] as $schema) {
            if ($db->selectOne("select has_schema_privilege(?, ?, 'CREATE') as ok", [$role, $schema])->ok) {
                $violations[] = "{$role}: CREATE en el esquema {$schema}";
            }
        }
        if ($db->selectOne("select has_database_privilege(?, current_database(), 'CREATE') as ok", [$role])->ok) {
            $violations[] = "{$role}: CREATE en la base de datos";
        }
    }

    return $violations;
}

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
});

it('REQ-CORE-077 · la aplicación anexa y lee, por el padre y directamente en una partición', function (string $table) {
    inOrganization(AL_A, function () use ($table) {
        expect(auditState(table: $table))->toBe('ok')
            ->and(DB::table($table)->count())->toBe(1);
    });
})->with(['audit_logs', 'audit_logs_2026']);

it('REQ-CORE-077 · la aplicación no corrige, no borra ni vacía, ni en el padre ni en una partición', function (string $table) {
    CoreData::seed('audit_logs', AL_A, CoreData::auditLog());

    inOrganization(AL_A, function () use ($table) {
        expect(DB::table($table)->count())->toBe(1)
            ->and(CoreData::state(fn () => DB::table($table)->update(['event' => 'fic.corregido'])))->toBe('42501')
            ->and(CoreData::state(fn () => DB::table($table)->delete()))->toBe('42501')
            ->and(CoreData::state(fn () => DB::statement("truncate {$table}")))->toBe('42501');
    });
})->with(['audit_logs', 'audit_logs_2026']);

it('REQ-CORE-077 · ni la plataforma ni el resolutor leen o escriben la auditoría', function (string $connection) {
    foreach (['audit_logs', 'audit_logs_2026'] as $table) {
        expect(CoreData::state(fn () => DB::connection($connection)->select("select count(*) from {$table}"), $connection))->toBe('42501', $table)
            ->and(CoreData::state(fn () => DB::connection($connection)->table($table)->insert(CoreData::auditLog(['organization_id' => AL_A])), $connection))->toBe('42501', $table);
    }
})->with(['pgsql_platform', 'pgsql_resolver']);

it('REQ-CORE-077 · REQ-CORE-057 · el catálogo da solo SELECT de tabla e INSERT por columna, sin id ni created_at, en el padre y en cada partición', function () {
    foreach (['audit_logs', ...auditPartitions()] as $table) {
        $granted = array_values(array_filter(
            ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'],
            fn (string $privilege): bool => DB::selectOne("select has_table_privilege('horarios_app', ?, ?) as ok", [$table, $privilege])->ok,
        ));
        $insertable = array_column(DB::select(
            "select attname from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped and has_column_privilege('horarios_app', attrelid, attnum, 'INSERT') order by attnum",
            [$table],
        ), 'attname');

        expect($granted)->toBe(['SELECT'], $table)
            ->and($insertable)->toBe(['organization_id', 'occurred_at', 'actor_type', 'actor_user_id', 'event', 'auditable_type', 'auditable_id', 'changes', 'context', 'request_id'], $table)
            ->and(DB::selectOne("select has_any_column_privilege('horarios_app', ?, 'UPDATE') as ok", [$table])->ok)->toBeFalse($table);
    }
});

it('REQ-CORE-077 · las particiones tienen exactamente los privilegios del padre, y el detector ve una diferencia (issue #79)', function () {
    expect(auditPrivilegeParityViolations())->toBe([]);

    foreach ([
        'grant update on audit_logs_2027 to horarios_app',
        'revoke insert on audit_logs_2027 from horarios_app',
        'grant select (event) on audit_logs_2027 to horarios_platform',
        'grant select on audit_logs_2027 to public',
    ] as $drift) {
        ProbeData::ownerSandbox(function () use ($drift) {
            DB::statement($drift);

            expect(implode(' ', auditPrivilegeParityViolations('pgsql_owner')))->toContain('audit_logs_2027');
        });
    }
});

it('REQ-CORE-077 · columnas cerradas: sin updated_at, public_id, IP ni agente de usuario, y sin FK al actor ni al objeto (DEC-63, DEC-81)', function () {
    $columns = array_column(DB::select(
        "select attname from pg_attribute where attrelid = 'audit_logs'::regclass and attnum > 0 and not attisdropped order by attnum",
    ), 'attname');
    expect($columns)->toBe(['id', 'organization_id', 'occurred_at', 'actor_type', 'actor_user_id', 'event', 'auditable_type', 'auditable_id', 'changes', 'context', 'request_id', 'created_at']);

    $foreign = array_column(DB::select("select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'audit_logs'::regclass and contype = 'f'"), 'def');
    expect($foreign)->toBe(['FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE RESTRICT'])
        // Nada referencia filas de auditoría (DEC-51).
        ->and(DB::selectOne("select count(*) as n from pg_constraint where contype = 'f' and confrelid = 'audit_logs'::regclass")->n)->toBe(0);
});

it('REQ-CORE-077 · existen los índices de los filtros por rango, actor y entidad, en el padre y en cada partición', function () {
    foreach (['audit_logs', ...auditPartitions()] as $table) {
        $definitions = implode("\n", array_column(DB::select('select indexdef from pg_indexes where schemaname = ? and tablename = ?', ['public', $table]), 'indexdef'));

        foreach ([
            '(organization_id, occurred_at)',
            '(organization_id, actor_user_id, occurred_at)',
            '(organization_id, auditable_type, auditable_id, occurred_at)',
        ] as $columns) {
            expect($definitions)->toContain("USING btree {$columns}");
        }
    }
});

it('REQ-CORE-077 · REQ-CORE-074 · en una organización archivada no se anexa, ni por el padre ni por la partición; el propietario sí (DEC-89)', function () {
    OrganizationData::setStatus(AL_A, 'archivada');

    inOrganization(AL_A, function () {
        expect(auditState())->toBe('55000')->and(auditState(table: 'audit_logs_2026'))->toBe('55000');
    });
    expect(CoreData::seed('audit_logs', AL_A, CoreData::auditLog()))->toBeInt();
});

it('REQ-CORE-078 · con el contexto A solo se leen las filas de A, por el padre y por la partición; sin contexto, ninguna', function (string $table) {
    CoreData::seed('audit_logs', AL_A, CoreData::auditLog(['event' => 'fic.a']));
    CoreData::seed('audit_logs', AL_B, CoreData::auditLog(['event' => 'fic.b']));

    inOrganization(AL_A, function () use ($table) {
        expect(DB::table($table)->pluck('event')->all())->toBe(['fic.a']);
    });
    expect(DB::table($table)->count())->toBe(0);
})->with(['audit_logs', 'audit_logs_2026']);

it('REQ-CORE-078 · no se anexa con la organización de B desde el contexto A, ni sin contexto', function (string $table) {
    inOrganization(AL_A, function () use ($table) {
        expect(auditState(['organization_id' => AL_B], $table))->toBe('42501');
    });
    expect(auditState(table: $table))->not->toBe('ok');
})->with(['audit_logs', 'audit_logs_2026']);

it('REQ-CORE-078 · el actor usuario lleva actor_user_id y el actor sistema no', function () {
    inOrganization(AL_A, function () {
        expect(auditState(['actor_type' => 'usuario']))->toBe('23514')
            ->and(auditState(['actor_type' => 'sistema', 'actor_user_id' => 1]))->toBe('23514')
            ->and(auditState(['actor_type' => 'otro']))->toBe('23514')
            // Sin FK al actor (DEC-63): un id que no existe se acepta.
            ->and(auditState(['actor_type' => 'usuario', 'actor_user_id' => 999999]))->toBe('ok')
            ->and(auditState())->toBe('ok');
    });
});

it('REQ-CORE-079 · particionada por rango de occurred_at, con límites anuales en UTC y sin partición DEFAULT', function () {
    expect(DB::selectOne("select pg_get_partkeydef('audit_logs'::regclass) as def")->def)->toBe('RANGE (occurred_at)')
        ->and(auditPartitions())->toBe(AL_PARTITIONS);

    foreach (AL_PARTITIONS as $partition) {
        expect(auditPartitionBound($partition))->toBe(auditYearBound((int) substr($partition, -4)), $partition);
    }
});

it('REQ-CORE-079 · el padre y cada partición tienen RLS forzada con la política única y el disparador de archivada', function () {
    $violations = RlsCatalog::violations(null, ['audit_logs', ...AL_PARTITIONS]);

    foreach (['rls', 'partitions', 'unique', 'organization_fk', 'organization_column', 'public_id', 'fk_actions', 'types', 'archived_trigger', 'global_unique'] as $category) {
        expect($violations[$category])->toBe([], $category);
    }
});

it('REQ-CORE-079 · la clave primaria y la unicidad compuesta incluyen la clave de partición', function () {
    $constraints = array_column(DB::select("select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'audit_logs'::regclass and contype in ('p', 'u') order by contype"), 'def');

    expect($constraints)->toBe(['PRIMARY KEY (id, occurred_at)', 'UNIQUE (organization_id, id, occurred_at)']);
});

it('REQ-CORE-079 · la fila va a la partición del año de su instante UTC y fuera de las particiones falla de forma visible', function () {
    inOrganization(AL_A, function () {
        // 31 de diciembre de 2026 a las 23:30 en Atlantic/Azores (UTC−1) ya es 2027 en UTC.
        expect(auditState(['occurred_at' => '2026-12-31 23:30:00-01', 'event' => 'fic.azores']))->toBe('ok')
            ->and(auditState(['occurred_at' => '2026-12-31 23:59:59+00', 'event' => 'fic.utc']))->toBe('ok')
            ->and(DB::table('audit_logs_2027')->pluck('event')->all())->toBe(['fic.azores'])
            ->and(DB::table('audit_logs_2026')->pluck('event')->all())->toBe(['fic.utc'])
            ->and(auditState(['occurred_at' => '2025-12-31 23:59:59+00']))->toBe('23514')
            ->and(auditState(['occurred_at' => '2029-01-01 00:00:00+00']))->toBe('23514');
    });
});

it('REQ-CORE-079 · existen, creadas por migración, las particiones del año en curso y del siguiente según el reloj real (DEC-80)', function () {
    // Reloj REAL a propósito (no el inyectado ni uno fijado): el CI falla cuando falte la migración del año siguiente.
    $year = (int) (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y');

    foreach ([$year, $year + 1] as $expected) {
        expect(auditPartitionBound("audit_logs_{$expected}"))->toBe(auditYearBound($expected), "falta la migración de la partición de {$expected}");
    }
});

it('REQ-CORE-079 · ningún rol de la aplicación puede crear tablas ni particiones, y el detector ve un CREATE concedido', function () {
    expect(auditCreatePrivilegeViolations())->toBe([]);

    $ddl = [
        'create table audit_logs_ddl (id bigint)',
        "create table audit_logs_2099 partition of audit_logs for values from ('2099-01-01 00:00:00+00') to ('2100-01-01 00:00:00+00')",
    ];
    foreach (['pgsql', 'pgsql_platform', 'pgsql_resolver'] as $connection) {
        foreach ($ddl as $sql) {
            expect(CoreData::state(fn () => DB::connection($connection)->statement($sql), $connection))->toBe('42501', "{$connection}: {$sql}");
        }
    }

    foreach (RlsCatalog::APP_ROLES as $role) {
        ProbeData::ownerSandbox(function () use ($role) {
            DB::statement("grant create on schema public to {$role}");

            expect(auditCreatePrivilegeViolations('pgsql_owner'))->toContain("{$role}: CREATE en el esquema public");
        });
    }
});

/** Ejecuta el `down()` de una migración de auditoría (solo dentro de un `ownerSandbox`, que lo revierte). */
function auditMigrationDown(string $file): void
{
    (require base_path("database/migrations/{$file}.php"))->down();
}

const AL_DOWN_PARENT = '2026_12_08_000012_create_audit_logs_table';
const AL_DOWN_PARTITIONS = [
    'audit_logs_2026' => '2026_12_08_000013_create_audit_logs_2026_partition',
    'audit_logs_2027' => '2026_12_08_000014_create_audit_logs_2027_partition',
    'audit_logs_2028' => '2026_12_08_000015_create_audit_logs_2028_partition',
];

it('REQ-CORE-079 · el down() de las migraciones de auditoría se niega a borrar lo que tiene almacenamiento, aunque el propietario sin contexto cuente cero filas', function (int $year) {
    ProbeData::ownerSandbox(function () use ($year) {
        // El almacenamiento que dejan otros tests no se libera al revertir: se parte de particiones vacías (también se revierte).
        DB::statement('truncate audit_logs');
        ProbeData::context(AL_A);
        DB::table('audit_logs')->insert(CoreData::auditLog(['organization_id' => AL_A, 'occurred_at' => "{$year}-06-01 10:00:00+00"]));
        ProbeData::context(null);
        expect(DB::table('audit_logs')->count())->toBe(0);

        $partition = "audit_logs_{$year}";
        foreach ([AL_DOWN_PARTITIONS[$partition] => $partition, AL_DOWN_PARENT => 'audit_logs'] as $file => $table) {
            expect(fn () => auditMigrationDown($file))->toThrow(RuntimeException::class, "No se borra «{$table}»");
        }
        expect(auditPartitions('pgsql_owner'))->toBe(AL_PARTITIONS);
    });
})->with([2026, 2027, 2028]);

it('REQ-CORE-079 · el down() de las migraciones de auditoría borra particiones y tabla sin almacenamiento', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('truncate audit_logs');

        foreach (array_reverse(AL_DOWN_PARTITIONS) as $file) {
            auditMigrationDown($file);
        }
        expect(auditPartitions('pgsql_owner'))->toBe([]);

        auditMigrationDown(AL_DOWN_PARENT);
        expect(DB::selectOne("select to_regclass('audit_logs')::text as name")->name)->toBeNull();
    });
});

// Paso 0.9 · REQ-CORE-057 · anexo inmutable de `id` y `created_at` (INV-003; spec 0.9 §6.1; DEC-116 y 117; ADR-004 §11;
// issues #91 y #79). Y los CHECK de formato de REQ-CORE-086.

it('REQ-CORE-057 · INV-003 · la aplicación no puede fijar created_at ni id al anexar, ni por el padre ni en una partición', function (string $table) {
    inOrganization(AL_A, function () use ($table) {
        expect(auditState(['created_at' => '2000-01-01 00:00:00+00'], $table))->toBe('42501')
            ->and(CoreData::state(fn () => DB::insert(
                "insert into {$table} (id, occurred_at, actor_type, event, auditable_type) overriding system value values (999999, '2026-12-08 10:00:00+00', 'sistema', 'fic.evento', 'fic_objeto')",
            )))->toBe('42501')
            ->and(DB::table($table)->count())->toBe(0);
    });
})->with(['audit_logs', 'audit_logs_2026']);

it('REQ-CORE-057 · sin esas columnas se acepta y created_at es el instante de la transacción', function (string $table) {
    inOrganization(AL_A, function () use ($table) {
        expect(auditState(table: $table))->toBe('ok')
            ->and(DB::selectOne("select created_at = now()::timestamptz(0) as ok from {$table}")->ok)->toBeTrue();
    });
})->with(['audit_logs', 'audit_logs_2026']);

it('REQ-CORE-057 · al propietario (sincronización de plantillas) el disparador le sustituye el created_at por now()', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::context(AL_A);
        DB::table('audit_logs')->insert(CoreData::auditLog(['organization_id' => AL_A, 'created_at' => '2000-01-01 00:00:00+00']));

        expect(DB::selectOne('select created_at = now()::timestamptz(0) as ok from audit_logs')->ok)->toBeTrue();
    });
});

it('REQ-CORE-057 · partition() copia exactamente los privilegios de tabla y por columna del padre, de cada rol y sin privilegios de columna espurios (#79)', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::createPartitioned('grant_probe', 'probe_organizations', 'occurred_at', function (Blueprint $table) {
            $table->timestampTz('occurred_at');
            $table->text('event');
            $table->text('extra')->nullable();
        }, ['SELECT']);
        DB::statement('grant insert (organization_id, occurred_at, event) on grant_probe to horarios_app');
        DB::statement('grant select (event) on grant_probe to horarios_platform');
        DB::statement('grant delete on grant_probe to horarios_platform');

        OrganizationSchema::partition('grant_probe', 'grant_probe_2026', '2026-01-01 00:00:00+00', '2027-01-01 00:00:00+00');

        $acl = fn (string $table): array => array_column(DB::select(<<<'SQL'
            select pg_get_userbyid(a.grantee) || ' ' || a.privilege_type as entry
            from pg_class c cross join lateral aclexplode(c.relacl) a where c.oid = ?::regclass and a.grantee <> c.relowner
            union all
            select pg_get_userbyid(a.grantee) || ' ' || a.privilege_type || ' (' || att.attname || ')'
            from pg_attribute att join pg_class c on c.oid = att.attrelid cross join lateral aclexplode(att.attacl) a
            where c.oid = ?::regclass and att.attacl is not null and a.grantee <> c.relowner
            order by 1
            SQL, [$table, $table]), 'entry');

        expect($acl('grant_probe_2026'))->toBe($acl('grant_probe'))
            ->and($acl('grant_probe_2026'))->toBe([
                'horarios_app INSERT (event)', 'horarios_app INSERT (occurred_at)', 'horarios_app INSERT (organization_id)',
                'horarios_app SELECT', 'horarios_platform DELETE', 'horarios_platform SELECT (event)',
            ]);
    });
});

it('REQ-CORE-086 · INV-003 · la base de datos rechaza event, auditable_type o request_id fuera de formato y changes o context que no sean un objeto', function (array $overrides) {
    inOrganization(AL_A, function () use ($overrides) {
        expect(auditState($overrides))->toBe('23514');
    });
})->with([
    'evento con mayúsculas' => [['event' => 'Creado']],
    'evento con texto libre' => [['event' => 'se ha borrado']],
    'evento acabado en punto' => [['event' => 'fic.']],
    'tipo con nombre de clase' => [['auditable_type' => 'App\\Models\\User']],
    'tipo con punto' => [['auditable_type' => 'fic.objeto']],
    'request_id que no es un ULID en minúsculas' => [['request_id' => 'del-cliente']],
    'changes como lista' => [['changes' => '[1]']],
    'changes como cadena' => [['changes' => '"x"']],
    'context como número' => [['context' => '1']],
]);

it('REQ-CORE-057 · el down() de la migración del 0.9 devuelve el INSERT de tabla y el up() vuelve a dejarlo por columna', function () {
    ProbeData::ownerSandbox(function () {
        $migration = require base_path('database/migrations/2026_12_09_000001_make_audit_logs_append_columns_immutable.php');
        // La función del disparador la comparte `platform_audit_logs` (entrega 3): se revierte primero, como en un despliegue.
        $platformMigration = require base_path('database/migrations/2026_12_09_000002_create_platform_audit_logs_table.php');
        DB::statement('truncate platform_audit_logs');
        $platformMigration->down();
        $tableInsert = fn (string $table): bool => DB::selectOne("select has_table_privilege('horarios_app', ?, 'INSERT') as ok", [$table])->ok;

        $migration->down();
        foreach (['audit_logs', ...AL_PARTITIONS] as $table) {
            expect($tableInsert($table))->toBeTrue($table);
        }
        expect(auditPrivilegeParityViolations('pgsql_owner'))->toBe([])
            ->and(DB::selectOne("select count(*) as n from pg_trigger where tgname = 'set_audit_created_at'")->n)->toBe(0)
            ->and(DB::selectOne("select count(*) as n from pg_proc where proname = 'set_audit_created_at'")->n)->toBe(0);

        $migration->up();
        foreach (['audit_logs', ...AL_PARTITIONS] as $table) {
            expect($tableInsert($table))->toBeFalse($table);
        }
        // En el padre y en cada partición existente.
        expect(DB::selectOne("select count(*) as n from pg_trigger where tgname = 'set_audit_created_at'")->n)->toBe(1 + count(AL_PARTITIONS));

        $platformMigration->up();
        expect(DB::selectOne("select count(*) as n from pg_trigger where tgname = 'set_audit_created_at'")->n)->toBe(2 + count(AL_PARTITIONS));
    });
});
