<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Tabla real `people` (INV-001, INV-004, INV-015). REQ-CORE-061, 064, 071 y 074. Spec §5.1; DEC-57.

const PE_A = OrganizationData::ORG_A;
const PE_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
});

it('REQ-CORE-061 · horarios_app da de alta, lee y actualiza solo las personas de su organización', function () {
    inOrganization(PE_A, fn () => DB::table('people')->insert(CoreData::person(['family_name' => null])));
    inOrganization(PE_B, fn () => DB::table('people')->insert(CoreData::person(['given_name' => 'Ajena'])));

    inOrganization(PE_A, function () {
        expect(DB::table('people')->pluck('given_name')->all())->toBe(['Persona'])
            ->and(DB::table('people')->update(['family_name' => 'Cambiada']))->toBe(1)
            ->and(CoreData::state(fn () => DB::table('people')->insert(CoreData::person(['organization_id' => PE_B]))))->toBe('42501');
    });
    inOrganization(PE_B, fn () => expect(DB::table('people')->value('family_name'))->toBe('Ficticia'));
    expect(DB::table('people')->count())->toBe(0);   // sin contexto, ninguna fila
});

it('REQ-CORE-061 · horarios_app no cambia id, public_id, organization_id ni created_at de una persona', function (string $column, string $value) {
    inOrganization(PE_A, function () use ($column, $value) {
        DB::table('people')->insert(CoreData::person());

        expect(CoreData::state(fn () => DB::table('people')->update([$column => $value])))->toBe('42501')
            ->and(DB::table('people')->update(['given_name' => 'Otra', 'updated_at' => '2026-12-08 10:00:00+00']))->toBe(1);
    });
})->with([
    'id' => ['id', '999999'],
    'public_id' => ['public_id', '01m99999999999999999999999'],
    'organization_id' => ['organization_id', (string) PE_B],
    'created_at' => ['created_at', '2020-01-01 00:00:00+00'],
]);

it('REQ-CORE-061 · horarios_platform y horarios_resolver no leen personas', function (string $connection) {
    expect(CoreData::state(fn () => DB::connection($connection)->select('select count(*) from people'), $connection))->toBe('42501');
})->with(['pgsql_platform', 'pgsql_resolver']);

it('REQ-CORE-071 · horarios_app no borra personas, ni con SQL nativo: la baja es lógica', function () {
    expect(DB::selectOne("select has_table_privilege('horarios_app', 'people', 'DELETE') as ok")->ok)->toBeFalse();

    inOrganization(PE_A, function () {
        DB::table('people')->insert(CoreData::person());

        expect(CoreData::state(fn () => DB::delete('delete from people')))->toBe('42501')
            ->and(CoreData::state(fn () => DB::statement('truncate people')))->toBe('42501')
            ->and(DB::table('people')->update(['deleted_at' => '2026-12-08 10:00:00+00']))->toBe(1);
    });
});

it('REQ-CORE-064 · una organización con una persona no se borra (restrict_violation, 23001)', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::context(PE_A, 'pgsql_owner');
        DB::table('people')->insert(CoreData::person());

        expect(CoreData::state(fn () => DB::delete('delete from organizations where id = ?', [PE_A]), 'pgsql_owner'))->toBe('23001')
            ->and(DB::selectOne('select count(*) as n from organizations')->n)->toBe(1);
    });
    expect(RlsCatalog::rootReferenceViolations())->toBe([]);
});

it('REQ-CORE-074 · en una organización archivada no se insertan ni se actualizan personas; en la otra sí', function () {
    CoreData::seed('people', PE_A, CoreData::person());
    OrganizationData::setStatus(PE_A, 'archivada');

    inOrganization(PE_A, function () {
        expect(CoreData::state(fn () => DB::table('people')->insert(CoreData::person())))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('people')->update(['given_name' => 'otro'])))->toBe('55000')
            ->and(DB::table('people')->count())->toBe(1);
    });
    inOrganization(PE_B, fn () => expect(CoreData::state(fn () => DB::table('people')->insert(CoreData::person())))->toBe('ok'));
});

it('REQ-CORE-074 · horarios_owner sí escribe branches y personas de una archivada; en_purga permite borrarlas', function () {
    ProbeData::ownerSandbox(function () {
        OrganizationData::create(303, 'archivada');
        ProbeData::context(303, 'pgsql_owner');
        DB::table('people')->insert(CoreData::person());
        DB::table('branches')->insert(CoreData::branch());
        expect(DB::table('people')->update(['given_name' => 'Relleno']))->toBe(1)
            ->and(DB::table('branches')->update(['name' => 'Relleno']))->toBe(1);

        DB::update("update organizations set status = 'en_purga' where id = 303");
        expect(DB::delete('delete from people'))->toBe(1)->and(DB::delete('delete from branches'))->toBe(1);
    });
});
