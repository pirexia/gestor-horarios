<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Entrega 1 · Ayudante de migración y convenciones del esquema (INV-001, INV-011, INV-015).
// REQ-CORE-062, 063, 065, 066 y la parte de REQ-CORE-079 que es del ayudante y del catálogo (DEC-51).
// Cada requisito se prueba dos veces: el esquema real migrado no tiene violaciones y el detector SÍ las detecta en
// tablas malas creadas a propósito como horarios_owner dentro de una transacción que se revierte.

const SCH_VALID_PUBLIC_ID = '01arz3ndektsv4rrffq69g5fav';   // ULID de ejemplo, en minúsculas

/** Código SQLSTATE de la sentencia (o null si se acepta). La sentencia va en un punto de guardado: no aborta el sandbox. */
function schemaSqlState(Closure $statement): ?string
{
    DB::statement('savepoint sch_try');
    try {
        $statement();
        DB::statement('release savepoint sch_try');

        return null;
    } catch (QueryException $e) {
        DB::statement('rollback to savepoint sch_try');

        return (string) $e->errorInfo[0];
    }
}

/** @param  array<string, list<string>>  $violations */
function schemaOnlyEmpty(array $violations, string ...$categories): void
{
    foreach ($categories as $category) {
        expect($violations[$category])->toBe([], "categoría {$category}");
    }
}

// ---------------------------------------------------------------------------------------------------------------------
// REQ-CORE-062 · Formato de public_id
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-062 · el ayudante crea public_id text NOT NULL con el CHECK de ULID en minúsculas, y PostgreSQL rechaza lo que no lo es', function (string $value, ?string $state) {
    ProbeData::ownerSandbox(function () use ($value, $state) {
        ProbeData::seedOrganizations();
        OrganizationSchema::create('pid_table', 'probe_organizations', function (Blueprint $table) {
            $table->text('label')->nullable();
        });
        ProbeData::context(ProbeData::ORG_A, 'pgsql_owner');

        expect(schemaSqlState(fn () => DB::insert('insert into pid_table (public_id) values (?)', [$value])))->toBe($state);
    });
})->with([
    'válido' => [SCH_VALID_PUBLIC_ID, null],
    'mayúsculas' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV', '23514'],
    'mezcla de grafías' => ['01arz3ndektsv4rrffq69g5faV', '23514'],
    '25 caracteres' => ['01arz3ndektsv4rrffq69g5fa', '23514'],
    '27 caracteres' => ['01arz3ndektsv4rrffq69g5favv', '23514'],
    'primer carácter fuera de 0-7' => ['81arz3ndektsv4rrffq69g5fav', '23514'],
    'letra fuera del alfabeto (i)' => ['01arz3ndektsv4rrffq69g5fai', '23514'],
    'letra fuera del alfabeto (u)' => ['01arz3ndektsv4rrffq69g5fau', '23514'],
    'vacío' => ['', '23514'],
]);

it('REQ-CORE-062 · un public_id repetido en la misma organización se rechaza y en otra se acepta', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::seedOrganizations();
        OrganizationSchema::create('pid_unique', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());

        ProbeData::context(ProbeData::ORG_A, 'pgsql_owner');
        DB::insert('insert into pid_unique (public_id) values (?)', [SCH_VALID_PUBLIC_ID]);
        expect(schemaSqlState(fn () => DB::insert('insert into pid_unique (public_id) values (?)', [SCH_VALID_PUBLIC_ID])))->toBe('23505');

        ProbeData::context(ProbeData::ORG_B, 'pgsql_owner');
        expect(schemaSqlState(fn () => DB::insert('insert into pid_unique (public_id) values (?)', [SCH_VALID_PUBLIC_ID])))->toBeNull();
    });
});

// ---------------------------------------------------------------------------------------------------------------------
// REQ-CORE-063 · public_id por defecto, lista cerrada y organization_id
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-063 · una tabla creada con el ayudante sin opciones tiene public_id con su CHECK y su unicidad, y el esquema real no tiene violaciones', function () {
    schemaOnlyEmpty(RlsCatalog::violations(), 'public_id', 'organization_column');

    ProbeData::ownerSandbox(function () {
        OrganizationSchema::create('pid_default', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());

        $violations = RlsCatalog::violations('pgsql_owner', ['pid_default']);
        expect($violations)->toBe(array_fill_keys(array_keys($violations), []));
        $columns = array_column(DB::select("select column_name from information_schema.columns where table_name = 'pid_default'"), 'column_name');
        expect($columns)->toContain('public_id');
    });
});

it('REQ-CORE-063 · las tablas de la lista cerrada (role_permissions, module_subscriptions, audit_logs) no llevan public_id y cualquier otra sin él es una violación', function () {
    expect(OrganizationSchema::TABLES_WITHOUT_PUBLIC_ID)->toBe(['role_permissions', 'module_subscriptions', 'audit_logs'])
        ->and(RlsCatalog::WITHOUT_PUBLIC_ID)->toBe(OrganizationSchema::TABLES_WITHOUT_PUBLIC_ID);

    ProbeData::ownerSandbox(function () {
        DB::statement('drop table role_permissions');   // la real: se recrea como sonda y la transacción se revierte
        OrganizationSchema::create('role_permissions', 'probe_organizations', fn (Blueprint $table) => $table->text('scope')->nullable());
        $hasPublicId = fn (string $table): bool => DB::selectOne("select count(*) as n from information_schema.columns where table_name = ? and column_name = 'public_id'", [$table])->n === 1;
        expect($hasPublicId('role_permissions'))->toBeFalse()
            ->and(RlsCatalog::violations('pgsql_owner', ['role_permissions'])['public_id'])->toBe([]);

        // Fuera de la lista, omitir public_id (o no tener el CHECK ni la unicidad) es una violación.
        OrganizationSchema::create('exposed_without_pid', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable(), publicId: false);
        expect(RlsCatalog::violations('pgsql_owner', ['exposed_without_pid'])['public_id'])->toHaveCount(1);

        OrganizationSchema::create('pid_no_check', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable(), publicId: false);
        DB::statement('alter table pid_no_check add column public_id text not null');
        $messages = implode(' ', RlsCatalog::violations('pgsql_owner', ['pid_no_check'])['public_id']);
        expect($messages)->toContain('CHECK')->toContain('UNIQUE (organization_id, public_id)');

        DB::statement('create table pid_nullable (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id() references probe_organizations (id) on delete restrict, unique (organization_id, id), public_id varchar(26))');
        expect(implode(' ', RlsCatalog::violations('pgsql_owner', ['pid_nullable'])['public_id']))->toContain('text NOT NULL');
    });
});

it('REQ-CORE-063 · el catálogo falla con una tabla escrita a mano cuyo organization_id no es bigint, admite nulos o no tiene el DEFAULT del contexto (issue #29)', function (string $column, string $needle) {
    ProbeData::ownerSandbox(function () use ($column, $needle) {
        DB::statement("create table hand_written (id bigint generated always as identity primary key, {$column}, unique (organization_id, id))");
        DB::statement('alter table hand_written enable row level security');
        DB::statement('alter table hand_written force row level security');
        DB::statement('create policy organization_isolation on hand_written using (organization_id = app.current_organization_id()) with check (organization_id = app.current_organization_id())');

        $violations = RlsCatalog::violations('pgsql_owner', ['hand_written'])['organization_column'];
        expect($violations)->toHaveCount(1)->and($violations[0])->toContain($needle);
    });
})->with([
    'tipo integer' => ['organization_id integer not null default app.current_organization_id()', 'bigint'],
    'admite nulos' => ['organization_id bigint default app.current_organization_id()', 'admite nulos'],
    'sin DEFAULT' => ['organization_id bigint not null', 'sin DEFAULT'],
    'otro DEFAULT' => ['organization_id bigint not null default 1', 'sin DEFAULT'],
]);

it('REQ-CORE-063 · una tabla escrita a mano con bigint NOT NULL y el DEFAULT del contexto no tiene violaciones de organization_id', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create table hand_ok (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id(), unique (organization_id, id))');
        expect(RlsCatalog::violations('pgsql_owner', ['hand_ok'])['organization_column'])->toBe([]);
    });
});

// ---------------------------------------------------------------------------------------------------------------------
// REQ-CORE-065 · Acciones de FK y foreign()
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-065 · el esquema migrado no tiene FK con CASCADE, SET NULL o SET DEFAULT y toda FK compuesta tiene su índice hijo', function () {
    schemaOnlyEmpty(RlsCatalog::violations(), 'fk_actions', 'fk_index', 'foreign_keys');
});

it('REQ-CORE-065 · foreign() crea la FK compuesta NO ACTION por defecto, RESTRICT si se pide, con el índice (organization_id, columna)', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::create('fk_parent', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        OrganizationSchema::create('fk_child', 'probe_organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'parent_a_id', 'fk_parent');
            OrganizationSchema::foreign($table, 'parent_b_id', 'fk_parent', onDelete: 'restrict');
        });

        $types = array_column(DB::select(
            "select c.conname, c.confdeltype, c.confupdtype, c.confmatchtype from pg_constraint c where c.conrelid = 'fk_child'::regclass and c.contype = 'f' and c.conname not like '%organization_id_foreign'",
        ), null, 'conname');
        expect(array_column($types, 'confdeltype'))->toEqualCanonicalizing(['a', 'r'])
            ->and(array_unique(array_column($types, 'confupdtype')))->toBe(['a'])
            ->and(array_unique(array_column($types, 'confmatchtype')))->toBe(['s']);   // MATCH SIMPLE: nunca FULL

        $indexes = array_column(DB::select("select pg_get_indexdef(indexrelid) as def from pg_index where indrelid = 'fk_child'::regclass and not indisunique and not indisprimary"), 'def');
        expect(implode(' ', $indexes))->toContain('(organization_id, parent_a_id)')->toContain('(organization_id, parent_b_id)');

        $violations = RlsCatalog::violations('pgsql_owner', ['fk_parent', 'fk_child']);
        schemaOnlyEmpty($violations, 'fk_actions', 'fk_index', 'foreign_keys', 'organization_fk');
    });
});

it('REQ-CORE-065 · foreign() rechaza CASCADE, SET NULL, SET DEFAULT y cualquier otra acción de borrado', function (string $action) {
    ProbeData::ownerSandbox(function () use ($action) {
        OrganizationSchema::create('fk_parent', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        expect(fn () => OrganizationSchema::create('fk_bad', 'probe_organizations', fn (Blueprint $table) => OrganizationSchema::foreign($table, 'parent_id', 'fk_parent', onDelete: $action)))
            ->toThrow(InvalidArgumentException::class);
    });
})->with(['cascade', 'set null', 'SET NULL', 'set default', 'set null (parent_id)', 'delete']);

it('REQ-CORE-065 · el catálogo falla con una FK de sonda CASCADE, SET NULL, SET NULL (columna), SET DEFAULT, ON UPDATE CASCADE o MATCH FULL', function (string $clause) {
    ProbeData::ownerSandbox(function () use ($clause) {
        OrganizationSchema::create('fk_parent', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        DB::statement('create table fk_hand (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id() references probe_organizations (id) on delete restrict, unique (organization_id, id), parent_id bigint)');
        DB::statement('create index fk_hand_idx on fk_hand (organization_id, parent_id)');
        DB::statement("alter table fk_hand add constraint fk_hand_parent foreign key {$clause}");

        $violations = RlsCatalog::violations('pgsql_owner', ['fk_hand'])['fk_actions'];
        expect($violations)->not->toBe([])->and($violations[0])->toContain('fk_hand.fk_hand_parent');
    });
})->with([
    'ON DELETE CASCADE' => ['(organization_id, parent_id) references fk_parent (organization_id, id) on delete cascade'],
    'ON DELETE SET NULL' => ['(organization_id, parent_id) references fk_parent (organization_id, id) on delete set null (parent_id)'],
    'ON DELETE SET NULL sin lista' => ['(parent_id) references fk_parent (id) on delete set null'],
    'ON DELETE SET DEFAULT' => ['(parent_id) references fk_parent (id) on delete set default'],
    'ON UPDATE CASCADE' => ['(organization_id, parent_id) references fk_parent (organization_id, id) on update cascade'],
    'MATCH FULL' => ['(organization_id, parent_id) references fk_parent (organization_id, id) match full'],
]);

it('REQ-CORE-065 · el catálogo falla con una FK compuesta sin índice hijo que empiece por (organization_id, columna) y acepta la del ayudante', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::create('fk_parent', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        OrganizationSchema::create('fk_noidx', 'probe_organizations', fn (Blueprint $table) => OrganizationSchema::foreign($table, 'parent_id', 'fk_parent', withIndex: false));
        OrganizationSchema::create('fk_idx', 'probe_organizations', fn (Blueprint $table) => OrganizationSchema::foreign($table, 'parent_id', 'fk_parent'));

        expect(RlsCatalog::violations('pgsql_owner', ['fk_noidx'])['fk_index'])->toHaveCount(1)
            ->and(RlsCatalog::violations('pgsql_owner', ['fk_idx'])['fk_index'])->toBe([]);
    });
});

it('REQ-CORE-065 · una FK de foreign() con columna anulable admite NULL, con valor exige la misma organización y la acción restringe el borrado del padre', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::seedOrganizations();
        OrganizationSchema::create('fk_parent', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        OrganizationSchema::create('fk_child', 'probe_organizations', fn (Blueprint $table) => OrganizationSchema::foreign($table, 'parent_id', 'fk_parent', nullable: true));

        ProbeData::context(ProbeData::ORG_B, 'pgsql_owner');
        $parentOfB = DB::selectOne('insert into fk_parent (public_id) values (?) returning id', [SCH_VALID_PUBLIC_ID])->id;

        ProbeData::context(ProbeData::ORG_A, 'pgsql_owner');
        $parentOfA = DB::selectOne('insert into fk_parent (public_id) values (?) returning id', ['01arz3ndektsv4rrffq69g5faw'])->id;

        // NULL: no se comprueba (MATCH SIMPLE); con valor de la misma organización: se acepta; con el de B: se rechaza.
        expect(schemaSqlState(fn () => DB::insert('insert into fk_child (public_id, parent_id) values (?, null)', ['01arz3ndektsv4rrffq69g5fb0'])))->toBeNull()
            ->and(schemaSqlState(fn () => DB::insert('insert into fk_child (public_id, parent_id) values (?, ?)', ['01arz3ndektsv4rrffq69g5fb1', $parentOfA])))->toBeNull()
            ->and(schemaSqlState(fn () => DB::insert('insert into fk_child (public_id, parent_id) values (?, ?)', ['01arz3ndektsv4rrffq69g5fb2', $parentOfB])))->toBe('23503');

        // Borrar el padre con un hijo que lo referencia: NO ACTION lo rechaza (nunca borra ni anula en cascada).
        expect(schemaSqlState(fn () => DB::delete('delete from fk_parent where id = ?', [$parentOfA])))->toBe('23503')
            ->and(DB::selectOne('select count(*) as n from fk_child where parent_id = ?', [$parentOfA])->n)->toBe(1);
    });
});

it('REQ-CORE-065 · foreign() nombra la FK y el índice de forma explícita y determinista, sin pasar de 63 caracteres ni colisionar', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::create('fk_parent', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        $child = 'fk_child_rather_long_name';
        // Dos columnas que solo difieren al final: con el nombre truncado por PostgreSQL colisionarían.
        $columns = ['substitute_responsible_person_primary_id', 'substitute_responsible_person_backup_id'];
        $build = function () use ($child, $columns): array {
            OrganizationSchema::create($child, 'probe_organizations', function (Blueprint $table) use ($columns) {
                foreach ($columns as $column) {
                    OrganizationSchema::foreign($table, $column, 'fk_parent');
                }
                OrganizationSchema::foreign($table, 'short_id', 'fk_parent');
            });

            return [
                'foreign' => array_column(DB::select("select conname from pg_constraint where conrelid = ?::regclass and contype = 'f' and array_length(conkey, 1) = 2 order by conname", [$child]), 'conname'),
                'index' => array_column(DB::select('select c.relname from pg_index i join pg_class c on c.oid = i.indexrelid where i.indrelid = ?::regclass and not i.indisunique order by c.relname', [$child]), 'relname'),
            ];
        };

        $first = $build();
        OrganizationSchema::drop($child);
        expect($build())->toBe($first);   // determinista

        foreach (['foreign', 'index'] as $kind) {
            expect($first[$kind])->toHaveCount(3)->and(array_unique($first[$kind]))->toHaveCount(3);
            foreach ($first[$kind] as $name) {
                expect(strlen($name))->toBeLessThanOrEqual(63)->and($name)->toEndWith("_{$kind}");
            }
            // El que cabe conserva el nombre habitual; los largos llevan el hash corto antes del sufijo.
            expect($first[$kind])->toContain("{$child}_organization_id_short_id_{$kind}")
                ->and(preg_grep("/_[0-9a-f]{8}_{$kind}$/", $first[$kind]))->toHaveCount(2);
        }
    });
});

// ---------------------------------------------------------------------------------------------------------------------
// REQ-CORE-066 · Convenciones de tipos
// ---------------------------------------------------------------------------------------------------------------------

it('REQ-CORE-066 · ninguna columna del esquema migrado es varchar, char, timestamp sin zona, real, double precision ni money (las tablas del framework quedan fuera)', function () {
    expect(RlsCatalog::violations()['types'])->toBe([]);

    // No es un verde vacío: el framework SÍ usa varchar y está exento por el registro.
    expect(DB::selectOne("select count(*) as n from information_schema.columns where table_name = 'jobs' and data_type = 'character varying'")->n)->toBeGreaterThan(0);
});

it('REQ-CORE-066 · el catálogo detecta cada tipo prohibido en una tabla de organización', function (string $type, string $expected) {
    ProbeData::ownerSandbox(function () use ($type, $expected) {
        DB::statement("create table typed (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id(), unique (organization_id, id), bad {$type})");

        $violations = RlsCatalog::violations('pgsql_owner', ['typed'])['types'];
        expect($violations)->toHaveCount(1)->and($violations[0])->toContain($expected);
    });
})->with([
    'varchar' => ['varchar(255)', 'character varying'],
    'varchar sin longitud' => ['varchar', 'character varying'],
    'char' => ['char(2)', 'character'],
    'timestamp sin zona' => ['timestamp', 'timestamp without time zone'],
    'timestamp(0) sin zona' => ['timestamp(0)', 'without time zone'],
    'real' => ['real', 'real'],
    'double precision' => ['double precision', 'double precision'],
    'money' => ['money', 'money'],
    'array de varchar' => ['varchar(10)[]', 'character varying'],
]);

it('REQ-CORE-066 · REQ-CORE-093 · el catálogo de tipos recorre también la categoría plataforma: un varchar en platform_audit_logs se detecta', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('alter table platform_audit_logs add column bad varchar(10)');

        $violations = RlsCatalog::violations('pgsql_owner', ['platform_audit_logs'])['types'];
        expect($violations)->toHaveCount(1)->and($violations[0])->toContain('platform_audit_logs.bad')->toContain('character varying');
    });
});

it('REQ-CORE-066 · el catálogo acepta text, bigint, timestamptz, date, boolean, smallint, uuid y jsonb', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create table typed_ok (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id(), unique (organization_id, id), a text, b timestamptz, c date, d boolean, e smallint, f uuid, g jsonb, h text[])');
        expect(RlsCatalog::violations('pgsql_owner', ['typed_ok'])['types'])->toBe([]);
    });
});

it('REQ-CORE-066 · una tabla del ayudante con $table->string() o $table->timestamp() falla; con text() y timestampTz() no', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::create('typed_bad', 'probe_organizations', function (Blueprint $table) {
            $table->string('code');
            $table->timestamp('seen_at')->nullable();
        });
        OrganizationSchema::create('typed_good', 'probe_organizations', function (Blueprint $table) {
            $table->text('code');
            $table->timestampTz('seen_at')->nullable();
        });

        expect(RlsCatalog::violations('pgsql_owner', ['typed_bad'])['types'])->toHaveCount(2)
            ->and(RlsCatalog::violations('pgsql_owner', ['typed_good'])['types'])->toBe([]);
    });
});

// ---------------------------------------------------------------------------------------------------------------------
// Privilegios del ayudante (DEC-82, DEC-86) y tablas particionadas (DEC-51; parte de REQ-CORE-079)
// ---------------------------------------------------------------------------------------------------------------------

/** @return list<string> privilegios de tabla de un rol, en orden fijo. */
function schemaTablePrivileges(string $role, string $table): array
{
    return array_values(array_filter(
        ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'],
        fn (string $p): bool => DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, $table, $p])->ok,
    ));
}

it('REQ-CORE-061 · el ayudante concede a horarios_app solo SELECT, INSERT y el uso de la secuencia, sin UPDATE de tabla ni de columna, y nada a la plataforma ni al resolutor (DEC-82, DEC-86; issue #85)', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::create('grant_default', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable());

        expect(schemaTablePrivileges('horarios_app', 'grant_default'))->toBe(['SELECT', 'INSERT'])
            ->and(DB::selectOne("select has_any_column_privilege('horarios_app', 'grant_default', 'UPDATE') as ok")->ok)->toBeFalse()
            ->and(schemaTablePrivileges('horarios_platform', 'grant_default'))->toBe([])
            ->and(schemaTablePrivileges('horarios_resolver', 'grant_default'))->toBe([])
            ->and(DB::selectOne("select has_sequence_privilege('horarios_app', pg_get_serial_sequence('grant_default', 'id'), 'USAGE') as ok")->ok)->toBeTrue()
            ->and(DB::selectOne("select has_sequence_privilege('horarios_platform', pg_get_serial_sequence('grant_default', 'id'), 'USAGE') as ok")->ok)->toBeFalse();

        OrganizationSchema::create('grant_custom', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable(), privileges: ['SELECT']);
        expect(schemaTablePrivileges('horarios_app', 'grant_custom'))->toBe(['SELECT'])
            ->and(DB::selectOne("select has_sequence_privilege('horarios_app', pg_get_serial_sequence('grant_custom', 'id'), 'USAGE') as ok")->ok)->toBeFalse();

        OrganizationSchema::grant('grant_custom', ['DELETE']);
        expect(schemaTablePrivileges('horarios_app', 'grant_custom'))->toBe(['SELECT', 'DELETE']);
    });
});

it('REQ-CORE-061 · el ayudante no concede TRUNCATE, REFERENCES ni TRIGGER aunque se pidan', function (string $privilege) {
    ProbeData::ownerSandbox(function () use ($privilege) {
        expect(fn () => OrganizationSchema::create('grant_bad', 'probe_organizations', fn (Blueprint $table) => $table->text('label')->nullable(), privileges: ['SELECT', $privilege]))
            ->toThrow(InvalidArgumentException::class);
    });
})->with(['TRUNCATE', 'REFERENCES', 'TRIGGER', 'ALL']);

/** Crea `audit_probe` (particionada por `occurred_at`) con dos particiones anuales y devuelve su nombre. */
function schemaCreateAuditProbe(): string
{
    OrganizationSchema::createPartitioned('audit_probe', 'probe_organizations', 'occurred_at', function (Blueprint $table) {
        $table->timestampTz('occurred_at');
        $table->text('event');
    });
    OrganizationSchema::partition('audit_probe', 'audit_probe_2026', '2026-01-01 00:00:00+00', '2027-01-01 00:00:00+00');
    OrganizationSchema::partition('audit_probe', 'audit_probe_2027', '2027-01-01 00:00:00+00', '2028-01-01 00:00:00+00');

    return 'audit_probe';
}

it('REQ-CORE-079 · createPartitioned() crea la tabla padre con la clave de partición en la PK y en la unicidad compuesta, RLS forzada y la FK RESTRICT a la raíz', function () {
    ProbeData::ownerSandbox(function () {
        $table = schemaCreateAuditProbe();

        $key = DB::selectOne("select c.relkind, pg_get_partkeydef(c.oid) as part, (select pg_get_constraintdef(oid) from pg_constraint where conrelid = c.oid and contype = 'p') as pk from pg_class c where c.oid = 'audit_probe'::regclass");
        expect($key->relkind)->toBe('p')->and($key->part)->toBe('RANGE (occurred_at)')->and($key->pk)->toBe('PRIMARY KEY (id, occurred_at)');

        $unique = array_column(DB::select("select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = 'audit_probe'::regclass and contype = 'u'"), 'def');
        expect($unique)->toBe(['UNIQUE (organization_id, id, occurred_at)']);

        // Sin public_id (las particionadas no se exponen por identificador, DEC-81) y sin partición DEFAULT.
        expect(DB::selectOne("select count(*) as n from information_schema.columns where table_name = 'audit_probe' and column_name = 'public_id'")->n)->toBe(0)
            ->and(DB::selectOne("select count(*) as n from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'audit_probe'::regclass and pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT'")->n)->toBe(0);

        // El catálogo lo acepta íntegro: unicidad de tres columnas solo por ser particionada, RLS en el padre y cada partición.
        $violations = RlsCatalog::violations('pgsql_owner', [$table, 'audit_probe_2026', 'audit_probe_2027']);
        foreach (['rls', 'partitions', 'unique', 'organization_fk', 'organization_column', 'fk_actions', 'types'] as $category) {
            expect($violations[$category])->toBe([], "categoría {$category}");
        }
    });
});

it('REQ-CORE-079 · el catálogo admite la unicidad de tres columnas solo en una tabla particionada', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create table plain_three (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id(), occurred_at timestamptz not null, unique (organization_id, id, occurred_at))');
        DB::statement('alter table plain_three enable row level security');
        expect(implode(' ', RlsCatalog::violations('pgsql_owner', ['plain_three'])['unique']))->toContain('UNIQUE (organization_id, id)');

        DB::statement('create table part_two (id bigint generated always as identity, organization_id bigint not null default app.current_organization_id(), occurred_at timestamptz not null, primary key (id, occurred_at), unique (organization_id, id, occurred_at)) partition by range (occurred_at)');
        DB::statement('create table part_bad (id bigint generated always as identity, organization_id bigint not null default app.current_organization_id(), occurred_at timestamptz not null, primary key (id, occurred_at)) partition by range (occurred_at)');
        expect(RlsCatalog::violations('pgsql_owner', ['part_two'])['unique'])->toBe([])
            ->and(implode(' ', RlsCatalog::violations('pgsql_owner', ['part_bad'])['unique']))->toContain('clave de partición');
    });
});

it('REQ-CORE-079 · partition() aplica RLS forzada y los privilegios del padre (solo SELECT e INSERT) a cada partición', function () {
    ProbeData::ownerSandbox(function () {
        schemaCreateAuditProbe();

        foreach (['audit_probe', 'audit_probe_2026', 'audit_probe_2027'] as $table) {
            $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where oid = ?::regclass', [$table]);
            expect($flags->relrowsecurity)->toBeTrue()->and($flags->relforcerowsecurity)->toBeTrue("FORCE en {$table}")
                ->and(schemaTablePrivileges('horarios_app', $table))->toBe(['SELECT', 'INSERT'], "privilegios de {$table}")
                ->and(schemaTablePrivileges('horarios_platform', $table))->toBe([])
                ->and(schemaTablePrivileges('horarios_resolver', $table))->toBe([]);
        }

        // La partición copia lo que tenga el padre en el momento de crearla, no un valor fijo.
        OrganizationSchema::grant('audit_probe', ['DELETE']);
        OrganizationSchema::partition('audit_probe', 'audit_probe_2028', '2028-01-01 00:00:00+00', '2029-01-01 00:00:00+00');
        expect(schemaTablePrivileges('horarios_app', 'audit_probe_2028'))->toBe(['SELECT', 'INSERT', 'DELETE']);
    });
});

it('REQ-CORE-079 · partition() exige límites con desplazamiento explícito (instantes UTC, no dependen del TimeZone de la sesión)', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::createPartitioned('audit_probe', 'probe_organizations', 'occurred_at', fn (Blueprint $table) => $table->timestampTz('occurred_at'));

        expect(fn () => OrganizationSchema::partition('audit_probe', 'audit_probe_x', '2026-01-01', '2027-01-01'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => OrganizationSchema::partition('audit_probe', 'audit_probe_y', '2026-01-01 00:00:00', '2027-01-01 00:00:00'))->toThrow(InvalidArgumentException::class);
    });
});

it('REQ-CORE-079 · la fila va a la partición del año de su instante UTC y sin partición DEFAULT una fila fuera de rango falla', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::seedOrganizations();
        schemaCreateAuditProbe();
        ProbeData::context(ProbeData::ORG_A, 'pgsql_owner');

        // 31 de diciembre de 2026 a las 23:30 en Atlantic/Azores (UTC−1) es el 1 de enero de 2027 en UTC: partición 2027.
        DB::insert("insert into audit_probe (occurred_at, event) values ('2026-12-31 23:30:00-01', 'azores')");
        DB::insert("insert into audit_probe (occurred_at, event) values ('2026-12-31 23:30:00+00', 'utc')");
        $partition = fn (string $event): string => DB::selectOne('select tableoid::regclass::text as t from audit_probe where event = ?', [$event])->t;
        expect($partition('azores'))->toBe('audit_probe_2027')->and($partition('utc'))->toBe('audit_probe_2026');

        expect(schemaSqlState(fn () => DB::insert("insert into audit_probe (occurred_at, event) values ('2029-06-01 00:00:00+00', 'sin partición')")))->toBe('23514');
    });
});
