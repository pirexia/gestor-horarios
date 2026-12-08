<?php

use App\Support\Organization\OrganizationContext;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.8 · Carrera entre archivar y escribir (INV-001, INV-015). REQ-CORE-074; DEC-77; spec §5.5. Dos conexiones de
// verdad: una usa el cliente asíncrono de libpq, para que su sentencia quede esperando mientras el test sigue.

const RACE_A = OrganizationData::ORG_A;
const RACE_B = OrganizationData::ORG_B;

/** Sesiones abiertas por el test en curso: se cierran siempre, para que un fallo no retenga bloqueos para el siguiente. */
final class RaceSessions
{
    /** @var list<Connection> */
    public static array $open = [];
}

/** Segunda sesión, con las credenciales de la conexión indicada, ya dentro de una transacción con el contexto dado. */
function raceSession(string $connection, int $organization): Connection
{
    $config = config("database.connections.{$connection}");
    $quote = static fn (mixed $value): string => "'".addcslashes((string) $value, "'\\")."'";
    $session = pg_connect(sprintf(
        'host=%s port=%s dbname=%s user=%s password=%s',
        ...array_map($quote, [$config['host'], $config['port'], $config['database'], $config['username'], $config['password']]),
    ), PGSQL_CONNECT_FORCE_NEW);
    RaceSessions::$open[] = $session;
    pg_query($session, "begin; set local lock_timeout = '10s'; select set_config('app.organization_id', '{$organization}', true)");

    return $session;
}

/** Verdadero si la sesión queda esperando un bloqueo consultivo; falso si su sentencia termina sin esperar. */
function raceIsWaiting(Connection $session): bool
{
    $pid = pg_get_pid($session);
    for ($attempt = 0; $attempt < 200; $attempt++) {
        if (DB::connection('pgsql_owner')->selectOne("select 1 as ok from pg_locks where pid = ? and locktype = 'advisory' and not granted", [$pid]) !== null) {
            return true;
        }
        pg_consume_input($session);
        if (! pg_connection_busy($session)) {
            return false;
        }
        usleep(25_000);
    }

    return false;
}

/** SQLSTATE de la sentencia enviada («ok» si no falló). */
function raceResult(Connection $session): string
{
    $result = pg_get_result($session);
    $state = (string) pg_result_error_field($result, PGSQL_DIAG_SQLSTATE);
    while (pg_get_result($session) !== false) {
    }

    return $state === '' ? 'ok' : $state;
}

function raceBranch(string $code): string
{
    $publicId = CoreData::publicId();

    return "insert into branches (public_id, code, name, country_code, timezone) values ('{$publicId}', '{$code}', 'Sede Ficticia', 'ES', 'Europe/Madrid')";
}

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
});
afterEach(function () {
    foreach (RaceSessions::$open as $session) {
        pg_close($session);
    }
    RaceSessions::$open = [];
});

it('REQ-CORE-074 · una escritura que llega mientras se archiva espera y se rechaza al confirmarse el archivo', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();
    try {
        ProbeData::context(RACE_A, 'pgsql_owner');
        $owner->update("update organizations set status = 'archivada' where id = ?", [RACE_A]);

        $writer = raceSession('pgsql', RACE_A);
        pg_send_query($writer, raceBranch('FIC-A-01'));
        $waited = raceIsWaiting($writer);

        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }

    expect($waited)->toBeTrue()->and(raceResult($writer))->toBe('55000');
});

it('REQ-CORE-074 · archivar espera a la escritura en curso, que sigue actualizando sin interbloqueo; otra organización no espera', function () {
    $archiver = raceSession('pgsql_owner', RACE_A);
    $other = raceSession('pgsql_owner', RACE_B);

    $waited = app(OrganizationContext::class)->runFor(RACE_A, function () use ($archiver, $other): bool {
        DB::statement("set local lock_timeout = '5s'");
        DB::insert(raceBranch('FIC-A-01'));

        pg_send_query($archiver, "update organizations set status = 'archivada' where id = ".RACE_A);
        $waited = raceIsWaiting($archiver);

        // Con el archivo en cola, la misma transacción vuelve a pedir el compartido (OLD y NEW) y no se bloquea.
        expect(DB::update("update branches set name = 'Sede Ficticia renombrada'"))->toBe(1);
        DB::insert(raceBranch('FIC-A-02'));

        pg_send_query($other, "update organizations set status = 'archivada' where id = ".RACE_B);
        expect(raceIsWaiting($other))->toBeFalse()->and(raceResult($other))->toBe('ok');

        return $waited;
    });

    expect($waited)->toBeTrue()->and(raceResult($archiver))->toBe('ok');
    pg_query($archiver, 'commit');
    pg_query($other, 'rollback');
});
