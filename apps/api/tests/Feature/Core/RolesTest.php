<?php

use App\Support\Database\PlatformConnectionForbidden;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\TouchesPlatformConnection;
use Tests\Support\ProbeData;

// Paso 0.7 · Roles de PostgreSQL (INV-001, INV-015). Spec §11.4.

/** @return object{rolsuper: bool, rolbypassrls: bool, rolcreaterole: bool, rolcreatedb: bool, rolcanlogin: bool, rolreplication: bool} */
function roleAttributes(string $role): object
{
    return DB::selectOne(
        'select rolsuper, rolbypassrls, rolcreaterole, rolcreatedb, rolcanlogin, rolreplication from pg_roles where rolname = ?',
        [$role],
    );
}

it('REQ-CORE-007 · horarios_app no es superusuario ni tiene BYPASSRLS, CREATEROLE, CREATEDB; no posee tablas ni tiene TRUNCATE, REFERENCES o TRIGGER', function () {
    $app = roleAttributes('horarios_app');
    expect($app->rolsuper)->toBeFalse()
        ->and($app->rolbypassrls)->toBeFalse()
        ->and($app->rolcreaterole)->toBeFalse()
        ->and($app->rolcreatedb)->toBeFalse()
        ->and($app->rolreplication)->toBeFalse();

    expect(DB::selectOne("select count(*) as n from pg_class where relowner = 'horarios_app'::regrole")->n)->toBe(0);

    // No es miembro de ningún rol (ni hereda privilegios de otro, p. ej. pg_write_all_data).
    expect(DB::selectOne("select count(*) as n from pg_auth_members where member = 'horarios_app'::regrole")->n)->toBe(0);

    foreach (['TRUNCATE', 'REFERENCES', 'TRIGGER'] as $privilege) {
        $offenders = DB::select(
            "select c.relname from pg_class c join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = 'public' and c.relkind in ('r', 'p') and has_table_privilege('horarios_app', c.oid, ?)",
            [$privilege],
        );
        expect(array_column($offenders, 'relname'))->toBe([], "horarios_app no debe tener {$privilege}");
    }

    // Sin CREATE en el esquema ni TEMPORARY en la base: no puede crear objetos propios.
    expect(DB::selectOne("select has_schema_privilege('horarios_app', 'public', 'CREATE') as c")->c)->toBeFalse()
        ->and(DB::selectOne("select has_database_privilege('horarios_app', current_database(), 'TEMPORARY') as t")->t)->toBeFalse();
});

it('REQ-CORE-011 · horarios_app tiene tope de transacción ociosa y de sentencia, y horarios_owner (migraciones) no (db H6, infra/postgres/init-roles.sh)', function () {
    $settings = fn (string $text): array => $text === '{}' ? [] : explode(',', trim($text, '{}'));

    $app = $settings((string) DB::selectOne("select rolconfig::text as c from pg_roles where rolname = 'horarios_app'")->c);
    $owner = $settings((string) (DB::selectOne("select coalesce(rolconfig::text, '{}') as c from pg_roles where rolname = 'horarios_owner'")->c));

    expect($app)->toContain('idle_in_transaction_session_timeout=5min', 'statement_timeout=5min')
        ->and(implode(',', $owner))->not->toContain('statement_timeout');
    expect(DB::selectOne('show statement_timeout')->statement_timeout)->toBe('5min');
});

it('REQ-CORE-044 · horarios_platform tiene tope de sentencia (poda y purga de colas recorren tablas sin índice) y horarios_owner no (init-roles.sh)', function () {
    $platform = (string) DB::connection('pgsql_platform')->selectOne("select coalesce(rolconfig::text, '{}') as c from pg_roles where rolname = 'horarios_platform'")->c;

    expect($platform)->toContain('statement_timeout=15min');
});

it('REQ-CORE-029 · la conexión por defecto de la suite, la API y el worker es horarios_app', function () {
    expect(config('database.default'))->toBe('pgsql')
        ->and(config('database.connections.pgsql.username'))->toBe('horarios_app')
        ->and(DB::selectOne('select current_user as u, session_user as s')->u)->toBe('horarios_app')
        ->and(DB::selectOne('select session_user as s')->s)->toBe('horarios_app')
        ->and(DB::selectOne('select rolsuper as su from pg_roles where rolname = current_user')->su)->toBeFalse();
});

it('REQ-CORE-030 · tablas, secuencias y función de contexto son de horarios_owner y toda tabla de organización tiene FORCE', function () {
    $owner = roleAttributes('horarios_owner');
    expect($owner->rolsuper)->toBeFalse()->and($owner->rolbypassrls)->toBeFalse();

    $notOwned = DB::select(
        "select c.relname, c.relkind from pg_class c join pg_namespace n on n.oid = c.relnamespace
         where n.nspname = 'public' and c.relkind in ('r', 'p', 'S', 'v', 'm') and c.relowner <> 'horarios_owner'::regrole",
    );
    expect($notOwned)->toBe([]);

    $function = DB::selectOne(
        "select pg_get_userbyid(proowner) as owner from pg_proc where pronamespace = 'app'::regnamespace and proname = 'current_organization_id'",
    );
    expect($function->owner)->toBe('horarios_owner')
        ->and(DB::selectOne("select pg_get_userbyid(nspowner) as owner from pg_namespace where nspname = 'app'")->owner)->toBe('horarios_owner');

    $withoutForce = DB::select(
        "select c.relname from pg_class c join pg_namespace n on n.oid = c.relnamespace
         where n.nspname = 'public' and c.relkind in ('r', 'p') and not c.relforcerowsecurity
           and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'organization_id' and not a.attisdropped)",
    );
    expect($withoutForce)->toBe([]);

    ProbeData::seedOrganizations();   // DEC-25: organization_id referencia la raíz

    // El propietario también queda sujeto a la política (FORCE): sin contexto no ve las filas que acaba de insertar.
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();
    try {
        ProbeData::context(ProbeData::ORG_A, 'pgsql_owner');
        $owner->table('probe_parents')->insert(['public_id' => '0W000000000000000000000000', 'code' => 'OW-1', 'secret_note' => 'sintético']);
        expect($owner->table('probe_parents')->count())->toBe(1);
        ProbeData::context(null, 'pgsql_owner');
        expect($owner->table('probe_parents')->count())->toBe(0);
        ProbeData::context(ProbeData::ORG_B, 'pgsql_owner');
        expect($owner->table('probe_parents')->count())->toBe(0);
    } finally {
        $owner->rollBack();
    }
});

it('REQ-CORE-031 · horarios_platform tiene BYPASSRLS, no es superusuario y no es la conexión por defecto de la API ni del worker', function () {
    $platform = roleAttributes('horarios_platform');
    expect($platform->rolbypassrls)->toBeTrue()
        ->and($platform->rolsuper)->toBeFalse()
        ->and($platform->rolcreaterole)->toBeFalse()
        ->and($platform->rolcreatedb)->toBeFalse()
        ->and(config('database.connections.pgsql_platform.username'))->toBe('horarios_platform');

    foreach (['database.default', 'queue.connections.database.connection', 'queue.failed.database', 'queue.batching.database'] as $key) {
        expect(config($key))->not->toBe('pgsql_platform', "{$key} no puede apuntar a la conexión de plataforma");
    }

    ProbeData::seedOrganizations();   // DEC-25: organization_id referencia la raíz

    // Por su conexión propia sí se alcanza, y ve todas las organizaciones (BYPASSRLS).
    $conn = DB::connection('pgsql_platform');
    $conn->beginTransaction();
    try {
        expect($conn->selectOne('select current_user as u')->u)->toBe('horarios_platform');
        foreach ([ProbeData::ORG_A, ProbeData::ORG_B] as $i => $org) {
            $conn->table('probe_parents')->insert(['organization_id' => $org, 'public_id' => "0P0000000000000000000000{$i}0", 'code' => 'PL-1', 'secret_note' => 'sintético']);
        }
        expect($conn->table('probe_parents')->count())->toBe(2);
    } finally {
        $conn->rollBack();
    }
});

it('REQ-CORE-032 · resolver la conexión de plataforma durante una petición HTTP lanza una excepción y no abre la conexión', function () {
    // Fuera de una petición (consola) se resuelve con normalidad.
    expect(DB::connection('pgsql_platform')->selectOne('select current_user as u')->u)->toBe('horarios_platform');

    Route::get('/__sonda/plataforma', fn () => DB::connection('pgsql_platform')->select('select 1'));

    Exceptions::fake();
    $this->get('/__sonda/plataforma')->assertStatus(500);
    Exceptions::assertReported(PlatformConnectionForbidden::class);

    // La conexión resuelta antes se purgó al empezar la petición y la nueva no llegó a abrirse.
    expect(array_key_exists('pgsql_platform', DB::getConnections()))->toBeFalse();

    // Terminada la petición, vuelve a poder resolverse en consola.
    expect(DB::connection('pgsql_platform')->selectOne('select current_user as u')->u)->toBe('horarios_platform');
});

it('REQ-CORE-029 y REQ-CORE-031 · DB_URL solo alimenta la conexión por defecto; owner y platform no tienen url', function () {
    expect(config('database.connections.pgsql_owner.url'))->toBeNull()
        ->and(config('database.connections.pgsql_platform.url'))->toBeNull();
});

it('REQ-CORE-044 · failed_jobs solo admite INSERT a horarios_app; platform conserva el DML; app no lee, actualiza ni borra', function () {
    $privileges = fn (string $role, string $table): array => array_values(array_filter(
        ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'],
        fn (string $p): bool => DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, $table, $p])->ok,
    ));

    expect($privileges('horarios_app', 'failed_jobs'))->toBe(['INSERT'])
        ->and($privileges('horarios_platform', 'failed_jobs'))->toBe(['SELECT', 'INSERT', 'UPDATE', 'DELETE'])
        // jobs y job_batches: DML completo para app (el worker reserva, borra y actualiza lotes), nunca TRUNCATE.
        ->and($privileges('horarios_app', 'jobs'))->toBe(['SELECT', 'INSERT', 'UPDATE', 'DELETE'])
        ->and($privileges('horarios_app', 'job_batches'))->toBe(['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

    // La secuencia de failed_jobs: sin ella el INSERT de app no funcionaría.
    expect(DB::selectOne("select has_sequence_privilege('horarios_app', 'failed_jobs_id_seq', 'USAGE') as ok")->ok)->toBeTrue();

    // En ejecución: leer failed_jobs como horarios_app se rechaza (42501) y insertar funciona.
    $state = fn (Closure $q) => (function () use ($q) {
        try {
            DB::transaction($q);
        } catch (QueryException $e) {
            return $e->errorInfo[0];
        }

        return 'ok';
    })();
    expect($state(fn () => DB::select('select * from failed_jobs')))->toBe('42501')
        ->and($state(fn () => DB::update("update failed_jobs set queue = 'x'")))->toBe('42501')
        ->and($state(fn () => DB::delete('delete from failed_jobs')))->toBe('42501')
        ->and($state(fn () => DB::insert("insert into failed_jobs (uuid, connection, queue, payload, exception) values ('00000000-0000-0000-0000-000000000001', 'database', 'default', '{}', 'sintético')")))->toBe('ok');
});

it('REQ-CORE-044 · privilegios de las tres tablas de colas: app con DML en jobs y job_batches y uso de sus secuencias, plataforma con SELECT y DELETE, nadie con TRUNCATE (DEC-37)', function () {
    $has = fn (string $role, string $table, string $privilege): bool => DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, $table, $privilege])->ok;

    foreach (['jobs', 'job_batches'] as $table) {
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $privilege) {
            expect($has('horarios_app', $table, $privilege))->toBeTrue("horarios_app debe tener {$privilege} sobre {$table}");
        }
    }
    foreach (['jobs', 'job_batches', 'failed_jobs'] as $table) {
        foreach (['horarios_app', 'horarios_platform'] as $role) {
            expect($has($role, $table, 'TRUNCATE'))->toBeFalse("{$role} no debe tener TRUNCATE sobre {$table}");
        }
        foreach (['SELECT', 'DELETE'] as $privilege) {
            expect($has('horarios_platform', $table, $privilege))->toBeTrue("horarios_platform debe tener {$privilege} sobre {$table}");   // poda, purga, queue:failed y queue:retry
        }
    }
    // `queue:retry` vuelve a encolar: horarios_platform conserva su INSERT en jobs (db H1).
    expect($has('horarios_platform', 'jobs', 'INSERT'))->toBeTrue('horarios_platform debe conservar INSERT sobre jobs');

    foreach (['jobs_id_seq', 'failed_jobs_id_seq'] as $sequence) {
        expect(DB::selectOne("select has_sequence_privilege('horarios_app', ?, 'USAGE') as ok", [$sequence])->ok)->toBeTrue("horarios_app debe usar {$sequence}");
    }

    // En ejecución: la API encola (INSERT en jobs con su secuencia) y el worker borra, como horarios_app.
    DB::insert("insert into jobs (queue, payload, attempts, available_at, created_at) values ('default', '{}', 0, 0, 0)");
    expect(DB::delete('delete from jobs'))->toBe(1);
});

it('REQ-CORE-007 · ni horarios_app ni horarios_platform escriben en la tabla migrations', function () {
    foreach (['horarios_app', 'horarios_platform'] as $role) {
        foreach (['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
            expect(DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, 'migrations', $privilege])->ok)
                ->toBeFalse("{$role} no debe tener {$privilege} sobre migrations");
        }
    }
});

it('REQ-CORE-032 · un middleware global que usa la conexión de plataforma antes del enrutador también lanza la excepción', function () {
    $this->app->make(Kernel::class)->prependMiddleware(TouchesPlatformConnection::class);

    // Sin ninguna ruta coincidente: el middleware global corre igualmente antes del enrutador.
    Exceptions::fake();
    $this->get('/__sonda/no-existe');
    Exceptions::assertReported(PlatformConnectionForbidden::class);
    expect(array_key_exists('pgsql_platform', DB::getConnections()))->toBeFalse();
});
