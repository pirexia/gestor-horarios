<?php

use App\Support\Time\IanaTimezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Tabla real `branches` (INV-001, INV-004, INV-010, INV-011, INV-015). REQ-CORE-061, 064, 067 a 071 y 074.
// Spec §5.1, §9.3; DEC-57, 61, 62, 73 y 90.

const BR_A = OrganizationData::ORG_A;
const BR_B = OrganizationData::ORG_B;

beforeEach(function () {
    // Se borran DESPUÉS de que RefreshDatabase revierta (mismo patrón que OrganizationsTest).
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
});

/** @param  array<string, mixed>  $overrides */
function branchInsertState(array $overrides = []): string
{
    return CoreData::state(fn () => DB::table('branches')->insert(CoreData::branch($overrides)));
}

it('REQ-CORE-067 · el código es único en la organización y se repite en otra', function () {
    inOrganization(BR_A, function () {
        expect(branchInsertState())->toBe('ok')
            ->and(branchInsertState())->toBe('23505')
            ->and(branchInsertState(['code' => 'FIC-A-02']))->toBe('ok');
    });
    inOrganization(BR_B, fn () => expect(branchInsertState())->toBe('ok'));
});

it('REQ-CORE-067 · el código de un branch dado de baja se puede volver a usar, y solo hay un vigente (DEC-90)', function () {
    inOrganization(BR_A, function () {
        expect(branchInsertState())->toBe('ok');
        DB::table('branches')->where('code', 'FIC-A-01')->update(['deleted_at' => '2026-12-08 10:00:00+00']);

        expect(branchInsertState())->toBe('ok')
            ->and(branchInsertState())->toBe('23505')
            // Reactivar el dado de baja chocaría con el vigente.
            ->and(CoreData::state(fn () => DB::table('branches')->whereNotNull('deleted_at')->update(['deleted_at' => null])))->toBe('23505');
    });
});

it('REQ-CORE-068 · el código, la organización, el public_id, el id y la fecha de alta no se pueden cambiar (privilegio de columna)', function (string $column, string $value) {
    inOrganization(BR_A, function () use ($column, $value) {
        DB::table('branches')->insert(CoreData::branch());

        expect(CoreData::state(fn () => DB::table('branches')->update([$column => $value])))->toBe('42501');
    });
})->with([
    'code' => ['code', 'FIC-A-99'],
    'public_id' => ['public_id', '01m99999999999999999999999'],
    'organization_id' => ['organization_id', (string) BR_B],
    'id' => ['id', '999999'],
    'created_at' => ['created_at', '2020-01-01 00:00:00+00'],
]);

it('REQ-CORE-068 · los demás campos editables sí se actualizan', function () {
    inOrganization(BR_A, function () {
        DB::table('branches')->insert(CoreData::branch());

        $changed = DB::table('branches')->update([
            'name' => 'Sede Ficticia renombrada', 'country_code' => 'PT', 'region_code' => 'PT-11',
            'municipality_code' => null, 'timezone' => 'Europe/Lisbon', 'updated_at' => '2026-12-08 10:00:00+00',
        ]);

        expect($changed)->toBe(1)->and(DB::table('branches')->value('code'))->toBe('FIC-A-01');
    });
});

it('REQ-CORE-069 · una ubicación mal formada o incoherente se rechaza, al crear y al cambiar', function (array $location) {
    inOrganization(BR_A, function () use ($location) {
        expect(branchInsertState($location))->toBe('23514');

        DB::table('branches')->insert(CoreData::branch());
        expect(CoreData::state(fn () => DB::table('branches')->update($location)))->toBe('23514');
    });
})->with([
    'país en minúsculas' => [['country_code' => 'es', 'region_code' => null]],
    'país alfa-3' => [['country_code' => 'ESP', 'region_code' => null]],
    'país de una letra' => [['country_code' => 'E', 'region_code' => null]],
    'país con dígito' => [['country_code' => 'E1', 'region_code' => null]],
    'país vacío' => [['country_code' => '', 'region_code' => null]],
    'país con salto de línea' => [['country_code' => "ES\n", 'region_code' => null]],
    'región sin país' => [['region_code' => 'MD']],
    'región sin subdivisión' => [['region_code' => 'ES-']],
    'región demasiado larga' => [['region_code' => 'ES-ABCD']],
    'región en minúsculas' => [['region_code' => 'ES-md']],
    'región vacía' => [['region_code' => '']],
    'región de otro país' => [['region_code' => 'PT-11']],
    'municipio vacío' => [['municipality_code' => '']],
]);

it('REQ-CORE-069 · se admiten región y municipio sin informar y las formas ISO 3166-2 de una a tres posiciones', function (array $location) {
    inOrganization(BR_A, fn () => expect(branchInsertState($location))->toBe('ok'));
})->with([
    'sin región ni municipio' => [['region_code' => null, 'municipality_code' => null]],
    'región de una letra' => [['region_code' => 'ES-M']],
    'región numérica de Portugal' => [['country_code' => 'PT', 'region_code' => 'PT-30', 'timezone' => 'Atlantic/Madeira']],
    'región de tres posiciones' => [['country_code' => 'GB', 'region_code' => 'GB-LND', 'timezone' => 'Europe/London']],
]);

const BR_VALID_ZONES = ['Europe/Lisbon', 'Europe/Madrid', 'Atlantic/Canary', 'Atlantic/Azores', 'Atlantic/Madeira', 'America/Argentina/Buenos_Aires', 'UTC'];

const BR_INVALID_ZONES = [
    'desplazamiento' => ['+01:00'], 'abreviatura CET' => ['CET'], 'abreviatura GMT' => ['GMT'], 'Etc/GMT-1' => ['Etc/GMT-1'],
    'Etc/UTC' => ['Etc/UTC'], 'inexistente' => ['Europe/Ficticia'], 'minúsculas' => ['europe/lisbon'],
    'alias del sistema' => ['localtime'], 'posixrules' => ['posixrules'], 'Factory' => ['Factory'], 'con espacio' => ['Europe/Lisbon '],
    'árbol posix' => ['posix/Europe/Madrid'], 'árbol right' => ['right/Europe/Madrid'],
];

it('REQ-CORE-070 · la base de datos acepta un nombre IANA al crear y al cambiar, también por SQL nativo', function (string $zone) {
    inOrganization(BR_A, function () use ($zone) {
        expect(branchInsertState(['timezone' => $zone]))->toBe('ok')
            ->and(CoreData::state(fn () => DB::update('update branches set timezone = ?', [$zone])))->toBe('ok')
            ->and(DB::table('branches')->value('timezone'))->toBe($zone);
    });
})->with(BR_VALID_ZONES);

it('REQ-CORE-070 · la base de datos rechaza una zona que no es un nombre IANA, al crear y al cambiar, por SQL nativo', function (string $zone) {
    inOrganization(BR_A, function () use ($zone) {
        $insert = fn () => DB::insert(
            "insert into branches (public_id, code, name, country_code, timezone) values (?, 'FIC-A-09', 'Sede Ficticia', 'ES', ?)",
            [CoreData::publicId(), $zone],
        );
        expect(CoreData::state($insert))->toBe('23514');

        DB::table('branches')->insert(CoreData::branch());
        expect(CoreData::state(fn () => DB::update('update branches set timezone = ?', [$zone])))->toBe('23514');
    });
})->with(BR_INVALID_ZONES);

it('REQ-CORE-070 · el disparador también rige para horarios_owner (rellenos de migraciones)', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::context(BR_A, 'pgsql_owner');

        expect(CoreData::state(fn () => DB::table('branches')->insert(CoreData::branch(['timezone' => 'CET'])), 'pgsql_owner'))->toBe('23514');
    });
});

it('REQ-CORE-070 · el disparador rechaza posix/ y right/ aunque el tzdata de PostgreSQL los liste', function () {
    // Este PostgreSQL no empaqueta esos árboles: se ejecuta el cuerpo REAL de la función contra un catálogo que sí los trae.
    ProbeData::ownerSandbox(function () {
        DB::statement('create table public.fake_timezone_names (name text)');
        DB::statement("insert into public.fake_timezone_names values ('posix/Europe/Madrid'), ('right/Europe/Madrid'), ('Europe/Madrid')");
        $definition = DB::selectOne("select pg_get_functiondef('app.enforce_branch_timezone()'::regprocedure) as def")->def;
        expect($definition)->toContain('pg_catalog.pg_timezone_names');
        DB::unprepared(str_replace('pg_catalog.pg_timezone_names', 'public.fake_timezone_names', $definition));
        ProbeData::context(BR_A, 'pgsql_owner');

        $insert = fn (string $zone, string $code): string => CoreData::state(
            fn () => DB::table('branches')->insert(CoreData::branch(['timezone' => $zone, 'code' => $code])),
            'pgsql_owner',
        );
        expect($insert('Europe/Madrid', 'FIC-A-01'))->toBe('ok')
            ->and($insert('posix/Europe/Madrid', 'FIC-A-02'))->toBe('23514')
            ->and($insert('right/Europe/Madrid', 'FIC-A-03'))->toBe('23514');
    });
});

it('REQ-CORE-070 · el servidor acepta un nombre IANA', function (string $zone) {
    expect(IanaTimezone::isValid($zone))->toBeTrue()
        ->and(Validator::make(['timezone' => $zone], ['timezone' => ['required', new IanaTimezone]])->passes())->toBeTrue();
})->with(BR_VALID_ZONES);

it('REQ-CORE-070 · el servidor rechaza una zona que no es un nombre IANA', function (mixed $zone) {
    expect(IanaTimezone::isValid($zone))->toBeFalse()
        ->and(Validator::make(['timezone' => $zone], ['timezone' => ['required', new IanaTimezone]])->passes())->toBeFalse();
})->with(BR_INVALID_ZONES + ['vacío' => [''], 'número' => [1], 'lista' => [['Europe/Madrid']], 'nombre antiguo' => ['US/Eastern']]);

it('REQ-CORE-070 · el error de zona está traducido en es-ES, en y pt-PT', function (string $locale, string $expected) {
    app()->setLocale($locale);

    $validator = Validator::make(['timezone' => 'CET'], ['timezone' => [new IanaTimezone]]);

    expect($validator->errors()->first('timezone'))->toContain($expected)->toContain('timezone');
})->with([['es', 'zona horaria IANA'], ['en', 'IANA time zone name'], ['pt_PT', 'fuso horário IANA']]);

it('REQ-CORE-070 · todo lo que admite el servidor lo admite la base de datos (versiones de tzdata de PHP y PostgreSQL)', function () {
    $php = DateTimeZone::listIdentifiers();
    $missing = DB::select(
        'select n as name from jsonb_array_elements_text(?::jsonb) as n where n not in (select name from pg_timezone_names)',
        [json_encode($php)],
    );

    expect(count($php))->toBeGreaterThan(400)->and($missing)->toBe([])
        ->and(array_values(array_filter($php, fn (string $z) => ! str_contains($z, '/') || str_starts_with($z, 'Etc/'))))->toBe(['UTC']);
});

it('REQ-CORE-071 · horarios_app no borra branches, ni con SQL nativo: la baja es lógica', function () {
    expect(DB::selectOne("select has_table_privilege('horarios_app', 'branches', 'DELETE') as ok")->ok)->toBeFalse();

    inOrganization(BR_A, function () {
        DB::table('branches')->insert(CoreData::branch());

        expect(CoreData::state(fn () => DB::delete('delete from branches')))->toBe('42501')
            ->and(CoreData::state(fn () => DB::statement('truncate branches')))->toBe('42501')
            ->and(DB::table('branches')->update(['deleted_at' => '2026-12-08 10:00:00+00']))->toBe(1);
    });
});

it('REQ-CORE-061 · horarios_platform y horarios_resolver no leen branches', function (string $connection) {
    expect(CoreData::state(fn () => DB::connection($connection)->select('select count(*) from branches'), $connection))->toBe('42501');
})->with(['pgsql_platform', 'pgsql_resolver']);

it('REQ-CORE-064 · una organización con un branch no se borra (restrict_violation, 23001)', function () {
    ProbeData::ownerSandbox(function () {
        ProbeData::context(BR_A, 'pgsql_owner');
        DB::table('branches')->insert(CoreData::branch());

        expect(CoreData::state(fn () => DB::delete('delete from organizations where id = ?', [BR_A]), 'pgsql_owner'))->toBe('23001')
            ->and(DB::selectOne('select count(*) as n from organizations')->n)->toBe(1);
    });
    expect(RlsCatalog::rootReferenceViolations())->toBe([]);
});

it('REQ-CORE-074 · en una organización archivada no se insertan ni se actualizan branches; en la otra sí', function () {
    CoreData::seed('branches', BR_A, CoreData::branch());
    OrganizationData::setStatus(BR_A, 'archivada');

    inOrganization(BR_A, function () {
        expect(branchInsertState(['code' => 'FIC-A-02']))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('branches')->update(['name' => 'otro'])))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('branches')->update(['deleted_at' => '2026-12-08 10:00:00+00'])))->toBe('55000')
            ->and(DB::table('branches')->count())->toBe(1);
    });
    inOrganization(BR_B, fn () => expect(branchInsertState())->toBe('ok'));
});
