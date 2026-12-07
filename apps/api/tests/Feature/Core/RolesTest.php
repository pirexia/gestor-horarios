<?php

use App\Support\Database\PlatformConnectionForbidden;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;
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
        ->and(implode(',', $owner))->not->toContain('statement_timeout')
        // M4: las migraciones fallan pronto si no consiguen su bloqueo.
        ->and($owner)->toContain('lock_timeout=10s');
    expect(DB::selectOne('show statement_timeout')->statement_timeout)->toBe('5min');
});

it('REQ-CORE-044 · horarios_platform tiene tope de sentencia (poda y purga de colas recorren tablas sin índice) y horarios_owner no (init-roles.sh)', function () {
    $platform = (string) DB::connection('pgsql_platform')->selectOne("select coalesce(rolconfig::text, '{}') as c from pg_roles where rolname = 'horarios_platform'")->c;

    expect($platform)->toContain('statement_timeout=15min')
        // B7: como horarios_app, una transacción ociosa de plataforma no retiene bloqueos de las tablas de colas.
        ->and($platform)->toContain('idle_in_transaction_session_timeout=5min');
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

it('REQ-CORE-044 · failed_jobs solo admite INSERT a horarios_app; platform solo SELECT y DELETE; app no lee, actualiza ni borra', function () {
    $privileges = fn (string $role, string $table): array => array_values(array_filter(
        ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'],
        fn (string $p): bool => DB::selectOne('select has_table_privilege(?, ?, ?) as ok', [$role, $table, $p])->ok,
    ));

    expect($privileges('horarios_app', 'failed_jobs'))->toBe(['INSERT'])
        ->and($privileges('horarios_platform', 'failed_jobs'))->toBe(['SELECT', 'DELETE'])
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
    // Recorte de plataforma (db M2, issue #56): ni INSERT ni UPDATE en las tablas de colas, ni USAGE de sus secuencias.
    // `queue:retry` vuelve a encolar con la conexión por defecto (horarios_app), que sí tiene INSERT en `jobs`.
    foreach (['jobs', 'job_batches', 'failed_jobs'] as $table) {
        foreach (['INSERT', 'UPDATE'] as $privilege) {
            expect($has('horarios_platform', $table, $privilege))->toBeFalse("horarios_platform no debe tener {$privilege} sobre {$table}");
        }
    }
    foreach (['jobs_id_seq', 'failed_jobs_id_seq'] as $sequence) {
        foreach (['USAGE', 'UPDATE'] as $privilege) {
            expect(DB::selectOne('select has_sequence_privilege(?, ?, ?) as ok', ['horarios_platform', $sequence, $privilege])->ok)->toBeFalse("horarios_platform no debe tener {$privilege} sobre {$sequence}");
        }
    }
    // Y lo demás de plataforma no cambia: sus tablas de negocio siguen con el DML por defecto.
    expect($has('horarios_platform', 'probe_organizations', 'INSERT'))->toBeTrue();

    foreach (['jobs_id_seq', 'failed_jobs_id_seq'] as $sequence) {
        expect(DB::selectOne("select has_sequence_privilege('horarios_app', ?, 'USAGE') as ok", [$sequence])->ok)->toBeTrue("horarios_app debe usar {$sequence}");
    }

    // En ejecución: la API encola (INSERT en jobs con su secuencia) y el worker borra, como horarios_app.
    DB::insert("insert into jobs (queue, payload, attempts, available_at, created_at) values ('default', '{}', 0, 0, 0)");
    expect(DB::delete('delete from jobs'))->toBe(1);
});

/** SQL de un método de una migración (el heredoc de DB::unprepared), para ejecutarlo con otro nombre de rol. */
function migrationSql(string $file, string $method): string
{
    $source = (string) file_get_contents(base_path('database/migrations/'.$file));
    $start = strpos($source, 'function '.$method.'()');
    preg_match("/<<<'SQL'\R(.*?)\R\s*SQL\);/s", substr($source, (int) $start), $m);

    return $m[1];
}

it('REQ-CORE-007 · REQ-CORE-044 · las migraciones de privilegios FALLAN si falta un rol (no basta un aviso) y funcionan con los roles reales', function (string $file, string $role) {
    $sql = migrationSql($file, 'up');

    expect($sql)->toContain('RAISE EXCEPTION')->not->toContain('RAISE NOTICE')->toContain('init-roles.sh');

    // Con el rol cambiado por uno inexistente, dentro de una transacción del propietario que siempre se revierte.
    $broken = str_replace("'{$role}'", "'horarios_rol_inexistente'", str_replace("TO {$role}", 'TO horarios_rol_inexistente', $sql));
    expect($broken)->not->toBe($sql);

    try {
        ProbeData::ownerSandbox(fn () => DB::unprepared($broken));
        $code = null;
    } catch (QueryException $e) {
        $code = $e->errorInfo[0];
    }
    expect($code)->toBe('P0001');   // RAISE EXCEPTION
})->with([
    ['2026_12_01_000001_restrict_framework_table_privileges.php', 'horarios_app'],
    ['2026_12_03_000001_set_queue_table_privileges.php', 'horarios_app'],
    ['2026_12_04_000001_trim_platform_queue_privileges.php', 'horarios_platform'],
    ['2026_12_05_000001_grant_explicit_queue_table_privileges.php', 'horarios_app'],
    ['2026_12_05_000001_grant_explicit_queue_table_privileges.php', 'horarios_platform'],
]);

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

it('REQ-CORE-011 · init-roles.sh: HORARIOS_CI solo admite 1 y avisa; las contraseñas no llegan al registro del servidor; el recorte de colas es idempotente', function () {
    $script = base_path('../../infra/postgres/init-roles.sh');
    if (! is_file($script)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $source = (string) file_get_contents($script);

    expect($source)->toContain("SET log_statement = 'none';")->toContain("SET log_min_error_statement = 'panic';")
        ->toContain("ALTER ROLE horarios_owner SET lock_timeout = '10s';")
        ->toContain("ALTER ROLE horarios_platform SET idle_in_transaction_session_timeout = '5min';")
        ->toContain('REVOKE INSERT, UPDATE ON public.%I FROM horarios_platform');

    // Paso 0.8 (DEC-82, DEC-86, DEC-88, D-50): privilegios explícitos y cuarto rol. Ningún valor por defecto concede nada.
    expect($source)->toContain('ALTER ROLE horarios_resolver LOGIN NOSUPERUSER BYPASSRLS NOCREATEROLE NOCREATEDB NOREPLICATION PASSWORD %L')
        ->toContain('ALTER DEFAULT PRIVILEGES FOR ROLE horarios_owner REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;')
        ->toContain('ALTER DEFAULT PRIVILEGES FOR ROLE horarios_platform REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;')
        ->toContain('REVOKE EXECUTE ON FUNCTION app.current_organization_id() FROM PUBLIC;')
        ->toContain('GRANT EXECUTE ON FUNCTION app.current_organization_id() TO horarios_app, horarios_platform;')
        ->toContain('ALTER ROLE horarios_resolver CONNECTION LIMIT 10;')
        ->toContain("ALTER ROLE horarios_resolver SET statement_timeout = '30s';")
        ->toContain("ALTER ROLE horarios_resolver SET idle_in_transaction_session_timeout = '1min';")
        ->toContain('REVOKE CONNECT ON DATABASE postgres, template1 FROM PUBLIC;')
        ->not->toContain('GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES')
        ->not->toContain('GRANT USAGE, SELECT ON SEQUENCES');
    expect(preg_match('/ALTER DEFAULT PRIVILEGES[^;]*\bGRANT\b/s', $source))->toBe(0);   // ningún GRANT por defecto, a ningún rol
    // Los SET de registro van ANTES de cualquier ALTER ROLE ... PASSWORD.
    expect(strpos($source, "SET log_statement = 'none';"))->toBeLessThan((int) strpos($source, 'PASSWORD %L'));

    $run = function (array $env) use ($script): ProcessResult|Process {
        $process = new Process(['bash', $script], null, array_merge(
            ['HORARIOS_OWNER_PASSWORD' => 'corta', 'HORARIOS_APP_PASSWORD' => 'corta', 'HORARIOS_PLATFORM_PASSWORD' => 'corta', 'HORARIOS_RESOLVER_PASSWORD' => 'corta', 'PGHOST' => '127.0.0.1', 'PGPORT' => '1', 'HORARIOS_CI' => false],
            $env,
        ));
        $process->run();

        return $process;
    };

    $invalid = $run(['HORARIOS_CI' => 'true']);
    expect($invalid->getExitCode())->toBe(1)->and($invalid->getErrorOutput())->toContain('HORARIOS_CI solo admite el valor 1');

    $withoutResolver = $run(['HORARIOS_RESOLVER_PASSWORD' => false]);   // el cuarto rol exige su propia contraseña (D-50)
    expect($withoutResolver->getExitCode())->not->toBe(0)->and($withoutResolver->getErrorOutput())->toContain('falta HORARIOS_RESOLVER_PASSWORD');

    $short = $run([]);   // sin HORARIOS_CI, una contraseña corta se rechaza
    expect($short->getExitCode())->toBe(1)->and($short->getErrorOutput())->toContain('al menos 16 caracteres');

    $ci = $run(['HORARIOS_CI' => '1']);   // con 1 avisa y sigue (después falla al no haber servidor en el puerto 1)
    expect($ci->getErrorOutput())->toContain('AVISO: HORARIOS_CI=1')->not->toContain('al menos 16 caracteres');
});
