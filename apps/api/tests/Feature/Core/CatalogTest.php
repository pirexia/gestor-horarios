<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.7 · Test de catálogo de RLS y ayudante de migración (INV-001, INV-015; ADR-002 T-10). Spec §11.5.
//
// Cada requisito se prueba dos veces: el esquema real migrado no tiene violaciones, y el detector SÍ las detecta
// en tablas malas creadas a propósito como horarios_owner dentro de una transacción que se revierte.

/** Crea una tabla de organización "a mano" (sin el ayudante) con el defecto que se indique. */
function badOrgTable(string $name, string $defect, string $rootFk = 'restrict'): void
{
    $predicate = 'organization_id = app.current_organization_id()';
    $reference = match ($rootFk) {
        'restrict' => ' references probe_organizations (id) on delete restrict',
        'cascade' => ' references probe_organizations (id) on delete cascade',
        default => '',   // 'none': sin la clave foránea de DEC-25
    };
    DB::statement("create table {$name} (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id(){$reference}, unique (organization_id, id))");
    if ($defect === 'no_rls') {
        return;
    }
    DB::statement("alter table {$name} enable row level security");
    if ($defect !== 'no_force') {
        DB::statement("alter table {$name} force row level security");
    }
    $using = $defect === 'or_null' ? "({$predicate}) or app.current_organization_id() is null" : $predicate;
    $check = match ($defect) {
        'no_check' => null,
        'or_null_check' => "({$predicate}) or app.current_organization_id() is null",
        'check_true' => 'true',
        default => $predicate,
    };
    $withCheck = $check === null ? '' : " with check ({$check})";
    DB::statement("create policy organization_isolation on {$name} using ({$using}){$withCheck}");
}

it('REQ-CORE-008 · cada tabla con organization_id del esquema migrado tiene ENABLE, FORCE y la política con el predicado exacto', function () {
    $violations = RlsCatalog::violations();
    expect($violations['rls'])->toBe([]);

    // No es un verde vacío: la sonda existe y está cubierta.
    $tables = array_column(DB::select(
        "select c.relname from pg_class c join pg_attribute a on a.attrelid = c.oid and a.attname = 'organization_id'
         where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p')",
    ), 'relname');
    expect($tables)->toContain('probe_parents', 'probe_children');
});

it('REQ-CORE-008 · el detector del catálogo rechaza una tabla sin RLS, sin FORCE o con un predicado que concede filas sin contexto', function (string $defect) {
    ProbeData::ownerSandbox(function () use ($defect) {
        badOrgTable('bad_table', $defect);
        expect(RlsCatalog::violations('pgsql_owner', ['bad_table'])['rls'])->not->toBe([]);
    });
})->with(['no_rls', 'no_force', 'or_null', 'or_null_check', 'check_true', 'no_check']);

it('REQ-CORE-033 · cada tabla de organización tiene UNIQUE (organization_id, id) y toda FK entre ellas es compuesta', function () {
    $violations = RlsCatalog::violations();
    expect($violations['unique'])->toBe([])->and($violations['foreign_keys'])->toBe([]);
});

it('REQ-CORE-033 · DEC-25: toda tabla de organización referencia la tabla raíz con ON DELETE RESTRICT', function () {
    expect(RlsCatalog::violations()['organization_fk'])->toBe([]);
});

it('REQ-CORE-033 · el detector de DEC-25 rechaza una tabla sin la FK de organización, con ON DELETE CASCADE o que apunta a otra tabla de organización', function () {
    ProbeData::ownerSandbox(function () {
        badOrgTable('no_root_fk', 'ok', 'none');
        badOrgTable('cascade_root_fk', 'ok', 'cascade');
        badOrgTable('good_root_fk', 'ok');

        $violations = RlsCatalog::violations('pgsql_owner', ['no_root_fk', 'cascade_root_fk', 'good_root_fk'])['organization_fk'];
        expect($violations)->toHaveCount(2)
            ->and(implode(' ', $violations))->toContain('no_root_fk')->toContain('cascade_root_fk')->not->toContain('good_root_fk');

        // Apuntar a OTRA tabla de organización (que a su vez lleva organization_id) no es una raíz.
        DB::statement('create table to_org_table (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id() references good_root_fk (id) on delete restrict, unique (organization_id, id))');
        expect(RlsCatalog::violations('pgsql_owner', ['to_org_table'])['organization_fk'])->toHaveCount(1);
    });
});

it('REQ-CORE-033 · db#1: toda FK compuesta del esquema migrado tiene un índice hijo que empieza por (organization_id, columna)', function () {
    expect(RlsCatalog::violations()['fk_index'])->toBe([]);

    $indexes = DB::selectOne(
        "select pg_get_indexdef(i.indexrelid) as def from pg_index i where i.indrelid = 'probe_children'::regclass and not i.indisunique and not i.indisprimary",
    );
    expect($indexes->def)->toContain('(organization_id, parent_id)');   // no es un verde vacío
});

it('REQ-CORE-033 · el detector de índices de FK rechaza una FK compuesta sin índice hijo y acepta la del ayudante, con o sin índice propio cubriente', function () {
    ProbeData::ownerSandbox(function () {
        badOrgTable('idx_parent', 'ok');
        DB::statement('create table idx_child (id bigint generated always as identity primary key, organization_id bigint not null default app.current_organization_id() references probe_organizations (id) on delete restrict, parent_id bigint not null, unique (organization_id, id), foreign key (organization_id, parent_id) references idx_parent (organization_id, id))');
        expect(RlsCatalog::violations('pgsql_owner', ['idx_child'])['fk_index'])->toHaveCount(1);

        DB::statement('create index idx_child_cover on idx_child (organization_id, parent_id, id)');   // cubriente: empieza por las columnas de la FK
        expect(RlsCatalog::violations('pgsql_owner', ['idx_child'])['fk_index'])->toBe([]);

        // El ayudante crea el índice por defecto, y `withIndex: false` lo omite (el catálogo entonces lo exige).
        OrganizationSchema::create('helper_idx', 'probe_organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'parent_id', 'idx_parent');
        });
        OrganizationSchema::create('helper_noidx', 'probe_organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'parent_id', 'idx_parent', withIndex: false);
        });
        expect(RlsCatalog::violations('pgsql_owner', ['helper_idx'])['fk_index'])->toBe([])
            ->and(RlsCatalog::violations('pgsql_owner', ['helper_noidx'])['fk_index'])->toHaveCount(1);
    });
});

it('REQ-CORE-033 · el detector rechaza una FK simple y una tabla sin la unicidad compuesta', function () {
    ProbeData::ownerSandbox(function () {
        badOrgTable('bad_parent', 'ok');
        badOrgTable('bad_child', 'ok');
        DB::statement('alter table bad_child add column parent_id bigint');
        DB::statement('alter table bad_child add constraint bad_child_simple_fk foreign key (parent_id) references bad_parent (id)');
        expect(RlsCatalog::violations('pgsql_owner', ['bad_child'])['foreign_keys'])->not->toBe([]);

        DB::statement('create table no_unique (id bigint primary key, organization_id bigint not null default app.current_organization_id())');
        expect(RlsCatalog::violations('pgsql_owner', ['no_unique'])['unique'])->not->toBe([]);
    });
});

it('REQ-CORE-034 · toda tabla es de organización o figura en el registro de compartidas, incluidas las de colas', function () {
    expect(RlsCatalog::violations()['shared'])->toBe([]);

    $registry = config('organizations.shared_tables');
    foreach (['jobs', 'job_batches', 'failed_jobs', 'migrations'] as $table) {
        expect($registry)->toHaveKey($table);
        expect(DB::selectOne(
            "select count(*) as n from pg_attribute where attrelid = ?::regclass and attname = 'organization_id'",
            [$table],
        )->n)->toBe(0);
    }
});

it('REQ-CORE-034 · REQ-CORE-080 · el registro de tablas compartidas es exactamente el aprobado (ampliarlo exige aprobación del usuario)', function () {
    // La raíz de sonda (`fixture`, DEC-23) solo la registra el TestCase base; no forma parte del registro aprobado.
    expect(array_filter(config('organizations.shared_tables'), fn (string $category) => $category !== 'fixture'))->toBe([
        'migrations' => 'framework',
        'jobs' => 'framework',
        'job_batches' => 'framework',
        'failed_jobs' => 'framework',
        'organizations' => 'raiz',
    ])->and(config('organizations.security_definer_functions'))->toBe([]);
});

it('REQ-CORE-034 · el detector rechaza una tabla que no es de organización ni está registrada, y una compartida con organization_id', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create table orphan_table (id bigint primary key)');
        expect(RlsCatalog::violations('pgsql_owner')['shared'])->not->toBe([]);

        config()->set('organizations.shared_tables', config('organizations.shared_tables') + ['orphan_table' => 'catalogo']);
        expect(RlsCatalog::violations('pgsql_owner')['shared'])->toBe([]);

        badOrgTable('reserved_name', 'ok');
        config()->set('organizations.shared_tables', config('organizations.shared_tables') + ['reserved_name' => 'catalogo']);
        expect(RlsCatalog::violations('pgsql_owner')['shared'])->not->toBe([]);
    });
});

it('REQ-CORE-035 · una tabla creada solo con el ayudante cumple REQ-CORE-008, 028 y 033 sin ningún paso manual', function () {
    // Las tablas de sonda de los tests se crearon únicamente con el ayudante.
    $violations = RlsCatalog::violations(null, ['probe_parents', 'probe_children']);
    expect($violations)->toBe(array_fill_keys(array_keys($violations), []));

    // Y una tabla nueva creada en el momento, también (el DEFAULT, REQ-CORE-028, incluido).
    ProbeData::ownerSandbox(function () {
        ProbeData::seedOrganizations();
        OrganizationSchema::create('helper_parent', 'probe_organizations', function (Blueprint $table) {
            $table->text('code');
        });
        OrganizationSchema::create('helper_child', 'probe_organizations', function (Blueprint $table) {
            OrganizationSchema::foreign($table, 'parent_id', 'helper_parent');
        });

        $violations = RlsCatalog::violations('pgsql_owner', ['helper_parent', 'helper_child']);
        expect($violations)->toBe(array_fill_keys(array_keys($violations), []));

        ProbeData::context(ProbeData::ORG_A, 'pgsql_owner');
        DB::insert("insert into helper_parent (public_id, code) values ('01arz3ndektsv4rrffq69g5fav', 'H-1')");
        expect(DB::selectOne('select organization_id from helper_parent')->organization_id)->toBe(ProbeData::ORG_A);
    });
});

it('REQ-CORE-036 · el esquema migrado no tiene vistas sin security_invoker, vistas materializadas sobre organización ni SECURITY DEFINER sin registrar', function () {
    $violations = RlsCatalog::violations();
    expect($violations['views'])->toBe([])
        ->and($violations['security_definer'])->toBe([])
        ->and($violations['partitions'])->toBe([]);
});

it('REQ-CORE-036 · el detector rechaza una vista sin security_invoker y una vista materializada sobre una tabla de organización', function () {
    ProbeData::ownerSandbox(function () {
        badOrgTable('view_source', 'ok');
        DB::statement('create view bad_view as select * from view_source');
        expect(RlsCatalog::violations('pgsql_owner')['views'])->toHaveCount(1);

        DB::statement('drop view bad_view');
        DB::statement('create view good_view with (security_invoker = true) as select * from view_source');
        expect(RlsCatalog::violations('pgsql_owner')['views'])->toBe([]);

        DB::statement('create materialized view bad_matview as select * from view_source');
        expect(RlsCatalog::violations('pgsql_owner')['views'])->toHaveCount(1);
    });
});

it('REQ-CORE-036 · el detector rechaza una función SECURITY DEFINER fuera del registro o sin search_path fijado', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create function public.rogue_definer() returns int language sql security definer as $$ select 1 $$');
        expect(RlsCatalog::violations('pgsql_owner')['security_definer'])->toHaveCount(1);

        config()->set('organizations.security_definer_functions', ['public.rogue_definer']);
        expect(RlsCatalog::violations('pgsql_owner')['security_definer'])->toHaveCount(1); // registrada, pero sin search_path

        DB::statement('alter function public.rogue_definer() set search_path = pg_catalog');
        expect(RlsCatalog::violations('pgsql_owner')['security_definer'])->toBe([]);
    });
});

it('REQ-CORE-036 · toda partición de una tabla de organización necesita su propia RLS forzada', function () {
    ProbeData::ownerSandbox(function () {
        DB::statement('create table part_parent (id bigint generated always as identity, organization_id bigint not null default app.current_organization_id() references probe_organizations (id) on delete restrict, unique (organization_id, id)) partition by list (organization_id)');
        OrganizationSchema::enableRls('part_parent');
        DB::statement('create table part_child partition of part_parent for values in (1)');

        expect(RlsCatalog::violations('pgsql_owner', ['part_parent', 'part_child'])['partitions'])->not->toBe([]);

        OrganizationSchema::enableRls('part_child');
        $violations = RlsCatalog::violations('pgsql_owner', ['part_parent', 'part_child']);
        // El detector de public_id (REQ-CORE-063, 0.8) no es de este test: la tabla de arriba se creó a mano sin él.
        unset($violations['public_id']);
        expect($violations)->toBe(array_fill_keys(array_keys($violations), []));
    });
});
