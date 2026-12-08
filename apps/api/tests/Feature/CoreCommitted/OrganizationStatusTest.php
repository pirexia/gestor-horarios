<?php

use App\Support\Database\OrganizationSchema;
use App\Support\Organization\OrganizationContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;
use Tests\Support\RlsCatalog;

// Paso 0.8 · Estados de organización: transiciones y solo lectura de las archivadas (INV-001, INV-015). REQ-CORE-074;
// DEC-77, DEC-85 y DEC-89; ADR-003 §10. Las tablas del núcleo llegan en el tramo 2: se usan una normal y otra particionada
// creadas con el ayudante sobre la raíz real, confirmadas (las escriben tres roles) y borradas siempre.

const ST_A = OrganizationData::ORG_A;
const ST_B = OrganizationData::ORG_B;
const ST_TABLE = 'archived_probe';
const ST_LOG = 'archived_probe_log';

/** DDL confirmado como `horarios_owner` (el ayudante usa la conexión por defecto). */
function statusDdl(Closure $ddl): void
{
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    try {
        DB::transaction($ddl);
    } finally {
        DB::setDefaultConnection($previous);
    }
}

function createStatusTables(): void
{
    statusDdl(function (): void {
        OrganizationSchema::create(ST_TABLE, 'organizations', fn (Blueprint $table) => $table->text('label'), ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        OrganizationSchema::createPartitioned(ST_LOG, 'organizations', 'occurred_at', function (Blueprint $table) {
            $table->timestampTz('occurred_at');
            $table->text('label');
        }, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        OrganizationSchema::partition(ST_LOG, ST_LOG.'_2026', '2026-01-01 00:00:00+00', '2027-01-01 00:00:00+00');
        // Solo en este test: la plataforma recibe privilegios para demostrar que el disparador también la frena.
        DB::statement('grant select, insert, update, delete on '.ST_TABLE.' to horarios_platform');
        DB::statement('grant usage on sequence '.ST_TABLE.'_id_seq to horarios_platform');
    });
}

/** Ejecuta como el rol dado (aplicación y propietario, con el contexto; plataforma, sin él) y devuelve el SQLSTATE. */
function writeAs(string $connection, int $organization, Closure $write): string
{
    try {
        if ($connection === 'pgsql') {
            app(OrganizationContext::class)->runFor($organization, fn () => $write(DB::connection()));
        } else {
            $db = DB::connection($connection);
            $db->transaction(function () use ($db, $connection, $organization, $write): void {
                if ($connection === 'pgsql_owner') {
                    ProbeData::context($organization, $connection);
                }
                $write($db);
            });
        }

        return 'ok';
    } catch (QueryException $e) {
        return (string) $e->errorInfo[0];
    }
}

function statusInsert(string $connection, int $organization, string $table = ST_TABLE): string
{
    static $sequence = 0;
    $sequence++;

    return writeAs($connection, $organization, fn ($db) => $table === ST_TABLE
        ? $db->insert('insert into '.ST_TABLE.' (organization_id, public_id, label) values (?, ?, ?)', [$organization, '01k'.str_pad((string) $sequence, 23, '0', STR_PAD_LEFT), 'x'])
        : $db->insert("insert into {$table} (organization_id, occurred_at, label) values (?, '2026-06-01 00:00:00+00', 'x')", [$organization]));
}

function statusUpdate(string $connection, int $organization, string $table = ST_TABLE): string
{
    return writeAs($connection, $organization, fn ($db) => $db->update("update {$table} set label = 'y' where organization_id = ?", [$organization]));
}

function statusDelete(string $connection, int $organization, string $table = ST_TABLE): string
{
    return writeAs($connection, $organization, fn ($db) => $db->delete("delete from {$table} where organization_id = ?", [$organization]));
}

beforeEach(function () {
    OrganizationData::createPair();
    createStatusTables();
    foreach ([ST_A, ST_B] as $organization) {
        expect(statusInsert('pgsql', $organization))->toBe('ok')->and(statusInsert('pgsql', $organization, ST_LOG))->toBe('ok');
    }
});
afterEach(function () {
    DB::purge('pgsql_platform');
    statusDdl(function (): void {
        OrganizationSchema::drop(ST_TABLE);
        OrganizationSchema::drop(ST_LOG);
    });
    OrganizationData::purge();
});

it('REQ-CORE-074 · en una organización archivada la aplicación no inserta, actualiza ni borra, tampoco en particiones', function () {
    OrganizationData::setStatus(ST_A, 'archivada');

    foreach ([ST_TABLE, ST_LOG, ST_LOG.'_2026'] as $table) {
        expect(statusInsert('pgsql', ST_A, $table))->toBe('55000', "insert {$table}")
            ->and(statusUpdate('pgsql', ST_A, $table))->toBe('55000', "update {$table}")
            ->and(statusDelete('pgsql', ST_A, $table))->toBe('55000', "delete {$table}");
    }
    // La otra organización no se ve afectada.
    expect(statusInsert('pgsql', ST_B))->toBe('ok')->and(statusUpdate('pgsql', ST_B))->toBe('ok')->and(statusDelete('pgsql', ST_B))->toBe('ok');
});

it('REQ-CORE-074 · la plataforma, con BYPASSRLS y privilegios, tampoco escribe en una archivada, ni mueve filas hacia o desde ella', function () {
    OrganizationData::setStatus(ST_A, 'archivada');

    expect(statusInsert('pgsql_platform', ST_A))->toBe('55000')
        ->and(statusUpdate('pgsql_platform', ST_A))->toBe('55000')
        ->and(statusDelete('pgsql_platform', ST_A))->toBe('55000')
        ->and(writeAs('pgsql_platform', ST_A, fn ($db) => $db->update('update '.ST_TABLE.' set organization_id = ? where organization_id = ?', [ST_B, ST_A])))->toBe('55000')
        ->and(writeAs('pgsql_platform', ST_B, fn ($db) => $db->update('update '.ST_TABLE.' set organization_id = ? where organization_id = ?', [ST_A, ST_B])))->toBe('55000')
        ->and(statusInsert('pgsql_platform', ST_B))->toBe('ok');
});

it('REQ-CORE-074 · horarios_owner sí escribe en una archivada, con su contexto (rellenos de migraciones, DEC-89)', function () {
    OrganizationData::setStatus(ST_A, 'archivada');

    foreach ([ST_TABLE, ST_LOG] as $table) {
        expect(statusInsert('pgsql_owner', ST_A, $table))->toBe('ok', "insert {$table}")
            ->and(statusUpdate('pgsql_owner', ST_A, $table))->toBe('ok', "update {$table}")
            ->and(statusDelete('pgsql_owner', ST_A, $table))->toBe('ok', "delete {$table}");
    }
});

it('REQ-CORE-074 · suspendida no tiene barrera de escritura en la base de datos y en_purga permite borrar (DEC-85)', function () {
    OrganizationData::setStatus(ST_A, 'suspendida');
    expect(statusInsert('pgsql', ST_A))->toBe('ok')->and(statusUpdate('pgsql', ST_A))->toBe('ok');

    OrganizationData::setStatus(ST_A, 'archivada');
    OrganizationData::setStatus(ST_A, 'en_purga');
    expect(statusDelete('pgsql_platform', ST_A))->toBe('ok')
        ->and(statusDelete('pgsql', ST_A, ST_LOG))->toBe('ok');
});

it('REQ-CORE-074 · una fila de una organización que la sesión no ve se rechaza en cerrado (42501)', function () {
    expect(writeAs('pgsql', ST_A, fn ($db) => $db->insert('insert into '.ST_TABLE." (organization_id, public_id, label) values (?, '01k00000000000000000000999', 'x')", [ST_B])))->toBe('42501');
});

it('REQ-CORE-074 · las tablas creadas con el ayudante sobre la raíz real, y sus particiones, llevan el disparador', function () {
    $violations = RlsCatalog::violations(null, [ST_TABLE, ST_LOG, ST_LOG.'_2026']);

    expect($violations['archived_trigger'])->toBe([])->and($violations['partitions'])->toBe([]);
});
