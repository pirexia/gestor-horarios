<?php

use App\Support\Database\PlatformConnectionForbidden;
use App\Support\Database\PlatformConnectionGuard;
use App\Support\Organization\DatabaseOrganizationResolver;
use App\Support\Organization\OrganizationResolver;
use App\Support\Organization\OrganizationResolverUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Console\ProbeOrganizationCommand;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.8 · Resolución real de `public_id` con el cuarto rol sobre `organizations` (INV-001, INV-015). REQ-CORE-073 y 061;
// comandos del 0.7 (REQ-CORE-018, 048 y 049) con la implementación real. D-50, DEC-52 y DEC-75; ADR-003 §8.

const RT_A = OrganizationData::ORG_A;
const RT_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    app()->bind(OrganizationResolver::class, DatabaseOrganizationResolver::class);
});

function resolveReal(string $publicId): ?int
{
    return app(OrganizationResolver::class)->resolve($publicId);
}

function resolverState(string $sql): string
{
    try {
        DB::connection('pgsql_resolver')->select($sql);

        return 'ok';
    } catch (QueryException $e) {
        return (string) $e->errorInfo[0];
    }
}

it('REQ-CORE-073 · traduce el public_id a su ID interno, sin contexto y solo con la conexión pgsql_resolver, que cierra al terminar', function () {
    $connections = [];
    DB::listen(function ($query) use (&$connections) {
        $connections[$query->connectionName] = true;
    });

    expect(resolveReal(OrganizationData::publicId(RT_A)))->toBe(RT_A)
        ->and(resolveReal(OrganizationData::publicId(RT_B)))->toBe(RT_B)
        ->and(array_keys($connections))->toBe(['pgsql_resolver'])
        ->and(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();
});

it('REQ-CORE-073 · inexistente, mal formado o en mayúsculas devuelve null (la entrada no se normaliza)', function (string $publicId) {
    expect(resolveReal($publicId))->toBeNull();
})->with([
    'inexistente' => ['01k00000000000000000009999'],
    'mayúsculas del de A' => [strtoupper(OrganizationData::publicId(RT_A))],
    'ID interno' => ['101'],
    'texto' => ['no-es-un-ulid'],
    'vacío' => [''],
    'salto de línea al final' => [OrganizationData::publicId(RT_A)."\n"],
]);

it('REQ-CORE-073 · con una conexión que no es horarios_resolver lanza un error tipado, nunca null en silencio', function (string $other) {
    config([
        'database.connections.pgsql_resolver.username' => config("database.connections.{$other}.username"),
        'database.connections.pgsql_resolver.password' => config("database.connections.{$other}.password"),
    ]);
    DB::purge('pgsql_resolver');

    expect(fn () => resolveReal(OrganizationData::publicId(RT_A)))->toThrow(OrganizationResolverUnavailable::class);
})->with([
    'aplicación (sin BYPASSRLS: cero filas)' => ['pgsql'],
    'plataforma (con BYPASSRLS, pero otro rol)' => ['pgsql_platform'],
]);

it('REQ-CORE-073 · si la conexión del resolutor no abre, lanza el error tipado con su mensaje y el comando lo muestra', function (array $broken) {
    config(array_combine(array_map(fn (string $key) => "database.connections.pgsql_resolver.{$key}", array_keys($broken)), $broken));
    DB::purge('pgsql_resolver');
    ProbeData::seed();

    expect(fn () => resolveReal(OrganizationData::publicId(RT_A)))
        ->toThrow(OrganizationResolverUnavailable::class, __('organizations.console.resolver_unavailable'))
        ->and(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();

    [$exit, $touched] = runRealCommand(['--organization' => OrganizationData::publicId(RT_A)]);
    expect($exit)->not->toBe(0)->and($touched)->toBe([])
        ->and(Artisan::output())->toContain('DB_RESOLVER_PASSWORD')->not->toContain('SQLSTATE');
})->with([
    'sin contraseña' => [['password' => '']],
    'contraseña errónea' => [['password' => 'incorrecta-sintetica']],
    'puerto sin servidor' => [['port' => '1']],
]);

it('REQ-CORE-073 · un error que no es de conexión no se disfraza de resolutor no disponible', function () {
    config(['database.connections.pgsql_resolver.search_path' => 'app']);   // la tabla raíz deja de resolverse
    DB::purge('pgsql_resolver');

    expect(fn () => resolveReal(OrganizationData::publicId(RT_A)))->toThrow(QueryException::class);
});

it('REQ-CORE-073 · dentro de un trabajo de organización el resolutor real lanza y no abre la conexión', function () {
    $guard = app(PlatformConnectionGuard::class);
    $guard->enterOrganizationJob();
    try {
        expect(fn () => resolveReal(OrganizationData::publicId(RT_A)))->toThrow(PlatformConnectionForbidden::class, 'pgsql_resolver')
            ->and(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();
    } finally {
        $guard->leaveOrganizationJob();
    }
});

it('REQ-CORE-061 · horarios_resolver lee solo id y public_id de la raíz, de todas las filas, y nada más', function () {
    expect(DB::connection('pgsql_resolver')->selectOne('select count(*) as n from organizations')->n)->toBe(2)
        ->and(resolverState('select id, public_id from organizations'))->toBe('ok');

    foreach (['select name from organizations', 'select status from organizations', 'select * from organizations',
        'select id, public_id, created_at from organizations', "update organizations set public_id = 'x'", 'delete from organizations',
        "insert into organizations (public_id, name) values ('x', 'x')"] as $sql) {
        expect(resolverState($sql))->toBe('42501', $sql);
    }
});

/** @return array{int, list<string>} código de salida y consultas a datos de negocio */
function runRealCommand(array $arguments): array
{
    Artisan::registerCommand(new ProbeOrganizationCommand);
    $touched = [];
    DB::listen(function ($query) use (&$touched) {
        if (preg_match('/probe_(parents|children)/', $query->sql)) {
            $touched[] = $query->sql;
        }
    });

    return [Artisan::call('probe:organization', $arguments), $touched];
}

it('REQ-CORE-018 · REQ-CORE-048 · con el resolutor real, sin --organization o con un public_id que no existe no se lee ni escribe', function (array $arguments) {
    ProbeData::seed();

    [$exit, $touched] = runRealCommand($arguments + ['--write' => 'NO-DEBE-EXISTIR']);

    expect($exit)->not->toBe(0)->and($touched)->toBe([]);
})->with([
    'sin opción' => [[]],
    'inexistente' => [['--organization' => '01k00000000000000000009999']],
    'mayúsculas' => [['--organization' => strtoupper(OrganizationData::publicId(RT_A))]],
    'formato inválido' => [['--organization' => 'no-es-un-ulid']],
]);

it('REQ-CORE-049 · con el resolutor real y el public_id de A el comando solo lee y escribe filas de A', function () {
    ProbeData::seed();

    [$exit] = runRealCommand(['--organization' => OrganizationData::publicId(RT_A), '--write' => 'ESCRITA-POR-CLI']);

    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain(ProbeData::SENTINEL_A)->not->toContain(ProbeData::SENTINEL_B);
    inOrganization(RT_A, fn () => expect(DB::table('probe_parents')->where('code', 'ESCRITA-POR-CLI')->count())->toBe(1));
    inOrganization(RT_B, fn () => expect(DB::table('probe_parents')->where('code', 'ESCRITA-POR-CLI')->count())->toBe(0));
});
