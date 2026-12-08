<?php

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.8 · Carrera entre archivar y sincronizar plantillas (INV-001, INV-015). REQ-PERM-002, REQ-CORE-074; spec §5.5;
// #85 punto 2. Dos conexiones de verdad: el test archiva sin confirmar y el comando corre en OTRO proceso. El disparador
// de archivada exime a `horarios_owner` (DEC-89): solo el bloqueo y la relectura del comando evitan la escritura.

const SR_A = OrganizationData::ORG_A;
const SR_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(function () {
        OrganizationData::purge();
        DB::connection('pgsql_owner')->delete('delete from role_template_permissions');
        CoreData::purgePermissions();
    });
    OrganizationData::createPair();
    $permission = CoreData::permission();
    DB::connection('pgsql_owner')->insert(
        "insert into role_template_permissions (role_template_id, permission_id, scope) select id, ?, 'propio' from role_templates where system_key = 'empleado'",
        [$permission],
    );
    foreach ([SR_A, SR_B] as $organization) {
        foreach (DB::table('role_templates')->pluck('system_key') as $key) {
            CoreData::seed('roles', $organization, CoreData::systemRole($key));
        }
    }
});

it('REQ-PERM-002 · una organización archivada mientras el comando se ejecuta no se toca: espera al archivo y lee el estado después', function () {
    $grants = fn (int $organization) => inOrganization($organization, fn () => DB::table('role_permissions')->count());
    // El proceso hijo usa la MISMA base de datos que la suite (nunca la de desarrollo).
    $command = new Process([PHP_BINARY, 'artisan', 'roles:sync-templates'], base_path(), [
        'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'DB_DATABASE' => config('database.connections.pgsql.database'),
    ], timeout: 60);
    expect(config('database.connections.pgsql.database'))->toBe('horarios_test');

    $owner = DB::connection('pgsql_owner');
    $owner->beginTransaction();
    try {
        ProbeData::context(SR_A, 'pgsql_owner');
        $owner->update("update organizations set status = 'archivada' where id = ?", [SR_A]);

        $command->start();
        $waited = false;
        for ($attempt = 0; $attempt < 300 && ! $waited && $command->isRunning(); $attempt++) {
            $waited = $owner->selectOne("select 1 as ok from pg_locks where locktype = 'advisory' and not granted and database = (select oid from pg_database where datname = current_database())") !== null;
            usleep(25_000);
        }

        $owner->commit();
        $command->wait();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
        $command->stop();
    }

    expect($waited)->toBeTrue($command->getOutput().$command->getErrorOutput())
        ->and($command->getExitCode())->toBe(0, $command->getOutput().$command->getErrorOutput())
        ->and($grants(SR_A))->toBe(0)
        ->and($grants(SR_B))->toBe(1);
});
