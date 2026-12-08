<?php

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Raíz real `organizations` (INV-001, INV-015). REQ-CORE-060, 061, 062 y 064. Spec §5.1 y §9.1; ADR-003 §1, §2 y §7.

const OT_A = OrganizationData::ORG_A;
const OT_B = OrganizationData::ORG_B;

beforeEach(function () {
    // Se borran DESPUÉS de que RefreshDatabase revierta (mientras su transacción lee la raíz, el TRUNCATE esperaría).
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
});

/** SQLSTATE de una sentencia en la conexión dada («ok» si no falla), en su propio punto de guardado. */
function organizationState(?string $connection, string $sql): string
{
    try {
        DB::connection($connection)->transaction(fn () => DB::connection($connection)->select($sql));

        return 'ok';
    } catch (QueryException $e) {
        return (string) $e->errorInfo[0];
    }
}

it('REQ-CORE-060 · horarios_app solo ve la fila de su organización y sin contexto no ve ninguna', function () {
    expect(DB::select('select id from organizations'))->toBe([]);

    inOrganization(OT_A, function () {
        expect(array_column(DB::select('select id from organizations'), 'id'))->toBe([OT_A])
            ->and(DB::selectOne('select count(*) as n from organizations where id = ?', [OT_B])->n)->toBe(0);
    });
    inOrganization(OT_B, fn () => expect(array_column(DB::select('select id from organizations'), 'id'))->toBe([OT_B]));
});

it('REQ-CORE-060 · la raíz tiene ENABLE, FORCE y una sola política con el predicado exacto', function () {
    expect(RlsCatalog::violations()['root'])->toBe([])
        ->and(config('organizations.shared_tables')['organizations'])->toBe('raiz');
});

it('REQ-CORE-060 · el catálogo rechaza la raíz sin FORCE, sin RLS o con una política que concede filas sin contexto', function (string $sabotage) {
    ProbeData::ownerSandbox(function () use ($sabotage) {
        DB::unprepared($sabotage);

        expect(RlsCatalog::violations('pgsql_owner')['root'])->not->toBe([]);
    });
})->with([
    'sin FORCE' => ['alter table organizations no force row level security'],
    'sin RLS' => ['alter table organizations disable row level security'],
    'OR … IS NULL' => ['drop policy organization_isolation on organizations; create policy organization_isolation on organizations using (id = app.current_organization_id() or app.current_organization_id() is null) with check (id = app.current_organization_id())'],
]);

it('REQ-CORE-061 · horarios_app actualiza name, default_locale y updated_at de su fila y de ninguna otra', function () {
    inOrganization(OT_A, function () {
        expect(DB::update("update organizations set name = 'Ficticia A renombrada', default_locale = 'pt-PT', updated_at = now()"))->toBe(1)
            ->and(DB::update('update organizations set name = ? where id = ?', ['ajena', OT_B]))->toBe(0);
    });
    inOrganization(OT_B, fn () => expect(DB::selectOne('select name from organizations')->name)->toBe('Organización Ficticia B'));
});

it('REQ-CORE-061 · horarios_app con contexto no puede cambiar status ni public_id, ni insertar ni borrar organizaciones', function (string $sql) {
    inOrganization(OT_A, fn () => expect(organizationState(null, $sql))->toBe('42501'));
})->with([
    'status' => ["update organizations set status = 'suspendida'"],
    'public_id' => ["update organizations set public_id = '01k00000000000000000000999'"],
    'id' => ['update organizations set id = 999'],
    'created_at' => ['update organizations set created_at = now()'],
    'insert' => ["insert into organizations (id, public_id, name) values (999, '01k00000000000000000000999', 'x')"],
    'delete' => ['delete from organizations'],
]);

it('REQ-CORE-061 · horarios_platform solo lee id y status, de todas las organizaciones, y no escribe', function () {
    expect(array_column(DB::connection('pgsql_platform')->select('select id, status from organizations order by id'), 'id'))->toBe([OT_A, OT_B]);

    foreach (['select name from organizations', 'select public_id from organizations', 'select * from organizations',
        "update organizations set status = 'suspendida'", 'delete from organizations',
        "insert into organizations (id, public_id, name) values (999, '01k00000000000000000000999', 'x')"] as $sql) {
        expect(organizationState('pgsql_platform', $sql))->toBe('42501', $sql);
    }
});

it('REQ-CORE-062 · el public_id de la raíz es un ULID en minúsculas y único en toda la plataforma', function (string $publicId, string $state) {
    ProbeData::ownerSandbox(function () use ($publicId, $state) {
        ProbeData::context(303, 'pgsql_owner');

        expect(organizationState('pgsql_owner', "insert into organizations (id, public_id, name) values (303, '{$publicId}', 'Organización Ficticia C')"))->toBe($state);
    });
})->with([
    'válido' => ['01k00000000000000000000303', 'ok'],
    'mayúsculas' => ['01K00000000000000000000303', '23514'],
    'corto' => ['01k0000000000000000000303', '23514'],
    'letra fuera del alfabeto' => ['01k0000000000000000000030u', '23514'],
    'repetido (de A)' => [OrganizationData::publicId(OT_A), '23505'],
]);

it('REQ-CORE-060 · status solo admite los cuatro estados y default_locale una etiqueta de idioma', function (string $column, string $value, string $state) {
    ProbeData::ownerSandbox(function () use ($column, $value, $state) {
        ProbeData::context(303, 'pgsql_owner');
        $sql = "insert into organizations (id, public_id, name, {$column}) values (303, '01k00000000000000000000303', 'Organización Ficticia C', '{$value}')";

        expect(organizationState('pgsql_owner', $sql))->toBe($state);
    });
})->with([
    ['status', 'suspendida', 'ok'], ['status', 'en_purga', 'ok'], ['status', 'borrada', '23514'], ['status', 'Activa', '23514'],
    ['default_locale', 'en', 'ok'], ['default_locale', 'pt-PT', 'ok'], ['default_locale', 'ast-ES', 'ok'],
    ['default_locale', 'es_ES', '23514'], ['default_locale', 'es-es', '23514'], ['default_locale', 'ES', '23514'], ['default_locale', '', '23514'],
]);

it('REQ-CORE-060 · sin indicarlos, una organización nace activa y en es-ES', function () {
    inOrganization(OT_A, function () {
        $row = DB::selectOne('select status, default_locale, created_at, updated_at from organizations');
        expect($row->status)->toBe('activa')->and($row->default_locale)->toBe('es-ES')
            ->and($row->created_at)->not->toBeNull()->and($row->updated_at)->not->toBeNull();
    });
});

// REQ-CORE-064 sobre una tabla creada con el ayudante, que se revierte; las reales, en BranchesTest y PeopleTest.
it('REQ-CORE-064 · una organización con datos no se borra (restrict_violation, 23001)', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationSchema::create('org_child', 'organizations', fn (Blueprint $table) => $table->text('label')->nullable());
        ProbeData::context(OT_A, 'pgsql_owner');
        DB::insert("insert into org_child (public_id, label) values ('01k00000000000000000000001', 'x')");

        expect(organizationState('pgsql_owner', 'delete from organizations where id = '.OT_A))->toBe('23001')
            ->and(DB::selectOne('select count(*) as n from organizations')->n)->toBe(1);
    });
});

it('REQ-CORE-064 · toda tabla de organización del producto referencia organizations con ON DELETE RESTRICT', function () {
    expect(RlsCatalog::rootReferenceViolations())->toBe([]);
});

it('REQ-CORE-064 · el catálogo rechaza una FK a la raíz con CASCADE, sin FK o hacia otra raíz', function (string $reference) {
    ProbeData::ownerSandbox(function () use ($reference) {
        DB::statement("create table org_bad (id bigint primary key, organization_id bigint not null {$reference})");

        expect(RlsCatalog::rootReferenceViolations('pgsql_owner'))->toHaveCount(1);
    });
})->with([
    'cascade' => ['references organizations (id) on delete cascade'],
    'sin FK' => [''],
    'otra raíz' => ['references probe_organizations (id) on delete restrict'],
]);
