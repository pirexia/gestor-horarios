<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Queue\ProbeOrganizationJob;
use Tests\Support\ProbeData;

// Paso 0.7 · Poda diaria y purga por organización de las colas (ADR-002 §7.7, DEC-37). Spec §11.6 y §11.10.
//
// Las filas se siembran como `horarios_owner` (la aplicación no puede escribir de otra forma) y se leen con plataforma.

const PP_A = ProbeData::ORG_A;
const PP_B = ProbeData::ORG_B;

function insertFailedJob(string $payload, int $daysOld): string
{
    $uuid = (string) Str::uuid();
    DB::connection('pgsql_owner')->table('failed_jobs')->insert([
        'uuid' => $uuid, 'connection' => 'database', 'queue' => 'default', 'payload' => $payload,
        'exception' => 'prueba', 'failed_at' => now()->subDays($daysOld),
    ]);

    return $uuid;
}

function insertBatch(string $id, ?int $finishedDaysOld, int $createdDaysOld, ?int $cancelledDaysOld = null): string
{
    DB::connection('pgsql_owner')->table('job_batches')->insert([
        'id' => $id, 'name' => 'lote de prueba', 'total_jobs' => 1, 'pending_jobs' => $finishedDaysOld === null ? 1 : 0,
        'failed_jobs' => 0, 'failed_job_ids' => '[]', 'options' => null,
        'cancelled_at' => $cancelledDaysOld === null ? null : now()->subDays($cancelledDaysOld)->getTimestamp(),
        'created_at' => now()->subDays($createdDaysOld)->getTimestamp(),
        'finished_at' => $finishedDaysOld === null ? null : now()->subDays($finishedDaysOld)->getTimestamp(),
    ]);

    return $id;
}

/** @return list<string> */
function remainingBatches(): array
{
    return array_column(DB::connection('pgsql_platform')->select('select id from job_batches order by id'), 'id');
}

/** @return list<string> */
function remainingFailedUuids(): array
{
    return array_column(DB::connection('pgsql_platform')->select('select uuid from failed_jobs order by uuid'), 'uuid');
}

it('REQ-CORE-045 · la poda de failed_jobs borra solo lo de más de 7 días, con horarios_platform a través de la lista cerrada, y restaura la conexión', function () {
    $old = insertFailedJob('{"organization_id":101}', 8);
    $recent = insertFailedJob('{"organization_id":101}', 1);

    expect(Artisan::call('queue:prune-failed', ['--hours' => 168]))->toBe(0)
        ->and(remainingFailedUuids())->toBe([$recent])->not->toContain($old)
        ->and(config('queue.failed.database'))->toBe('pgsql')           // restaurada al terminar
        ->and(config('queue.batching.database'))->toBe('pgsql');
});

it('REQ-CORE-045 · la poda de job_batches borra solo los lotes de más de 7 días (terminados, sin terminar y cancelados)', function () {
    insertBatch('lote-terminado-viejo', 8, 9);
    insertBatch('lote-terminado-reciente', 1, 2);
    insertBatch('lote-sin-terminar-viejo', null, 9);
    insertBatch('lote-sin-terminar-reciente', null, 1);
    insertBatch('lote-cancelado-viejo', null, 9, 8);

    expect(Artisan::call('queue:prune-batches', ['--hours' => 168, '--unfinished' => 168, '--cancelled' => 168]))->toBe(0)
        ->and(remainingBatches())->toBe(['lote-sin-terminar-reciente', 'lote-terminado-reciente']);
});

it('REQ-CORE-045 · queue:work no está en la lista y sigue usando la conexión de la aplicación tras una poda', function () {
    insertFailedJob('{"organization_id":101}', 8);
    Artisan::call('queue:prune-failed', ['--hours' => 168]);

    // El worker real inserta en failed_jobs como horarios_app (solo INSERT): si la poda dejase la conexión desviada, fallaría.
    inOrganization(PP_A, fn () => app(Dispatcher::class)->dispatch(new ProbeOrganizationJob('write-and-fail', 'P-PODA')));
    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1)
        ->and(config('queue.failed.database'))->toBe('pgsql');
});

/** Encola un trabajo de organización de prueba y, si falla, lo deja en failed_jobs. */
function queueProbeJobAs(int $organizationId, string $mode = 'record'): void
{
    inOrganization($organizationId, fn () => app(Dispatcher::class)->dispatch(new ProbeOrganizationJob($mode, 'P-PURGA')));
}

/** @return list<int|string|null> organization_id de primer nivel de cada fila */
function organizationsOf(array $rows): array
{
    return array_map(fn (object $row) => json_decode($row->payload, true)['organization_id'] ?? null, $rows);
}

it('REQ-CORE-046 · purgar A borra sus trabajos pendientes y fallidos y deja los de B', function () {
    // Fallidos de A y de B (el worker los registra) y, después, pendientes de A y de B.
    queueProbeJobAs(PP_A, 'write-and-fail');
    queueProbeJobAs(PP_B, 'write-and-fail');
    $this->runWorker();
    queueProbeJobAs(PP_A);
    queueProbeJobAs(PP_B);
    expect($this->failedJobs())->toHaveCount(2)->and($this->pendingJobs())->toHaveCount(2);

    $exit = Artisan::call('organizations:purge-queue', ['--organization' => ProbeData::organizationPublicId(PP_A), '--force' => true]);

    expect($exit)->toBe(0)
        ->and(organizationsOf($this->pendingJobs()))->toBe([PP_B])
        ->and(organizationsOf($this->failedJobs()))->toBe([PP_B])
        ->and(Artisan::output())->toContain('1')
        ->and(config('queue.failed.database'))->toBe('pgsql');
});

it('REQ-CORE-046 · la igualdad es exacta sobre el organization_id de primer nivel: el id de A como subcadena de otro valor no se borra', function () {
    $owner = DB::connection('pgsql_owner');
    $row = fn (string $payload) => ['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'available_at' => time(), 'created_at' => time()];
    $owner->table('jobs')->insert([
        $row('{"uuid":"1","organization_id":101,"data":{}}'),                                     // de A: se borra
        $row('{"uuid":"2","organization_id":1010,"data":{}}'),                                    // otro id con el de A como prefijo
        $row('{"uuid":"3","organization_id":1101,"data":{}}'),                                    // ... como sufijo
        $row('{"uuid":"4","organization_id":"101","data":{}}'),                                   // texto, no el entero estampado
        $row('{"uuid":"5","organization_id":202,"data":{"organization_id":101}}'),                // de B con el id de A anidado
        $row('{"uuid":"6","organization_id":202,"data":{"nota":"\"organization_id\":101"}}'),     // de B con el literal dentro de un valor
        $row('{"uuid":"7","organization_id":null,"data":{}}'),                                    // sin organización
    ]);
    insertFailedJob('{"uuid":"a","organization_id":101,"data":{}}', 1);
    $keep = [
        insertFailedJob('{"uuid":"b","organization_id":1010,"data":{}}', 1),
        insertFailedJob('{"uuid":"c","organization_id":202,"data":{"organization_id":101}}', 1),
    ];

    expect(Artisan::call('organizations:purge-queue', ['--organization' => ProbeData::organizationPublicId(PP_A), '--force' => true]))->toBe(0);

    $left = array_map(fn (object $r) => json_decode($r->payload, true)['uuid'], $this->pendingJobs());
    expect($left)->toBe(['2', '3', '4', '5', '6', '7'])
        ->and(remainingFailedUuids())->toEqualCanonicalizing($keep);
});

it('REQ-CORE-046 · la salida y el registro llevan solo contadores, nunca el contenido del payload', function () {
    $owner = DB::connection('pgsql_owner');
    $owner->table('jobs')->insert([['queue' => 'default', 'payload' => '{"organization_id":101,"secreto":"'.ProbeData::SENTINEL_A.'"}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]]);
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });

    Artisan::call('organizations:purge-queue', ['--organization' => ProbeData::organizationPublicId(PP_A), '--force' => true]);

    expect(Artisan::output())->not->toContain(ProbeData::SENTINEL_A)->toContain('1')
        ->and(implode('', $logged))->not->toContain(ProbeData::SENTINEL_A)->toContain('queue.purge.organization');
});

it('REQ-CORE-046 · pide confirmación SIEMPRE (también fuera de producción) y, si se niega o no hay interacción, no borra nada; con --force no pregunta', function () {
    queueProbeJobAs(PP_A);
    $publicId = ProbeData::organizationPublicId(PP_A);

    $this->artisan('organizations:purge-queue', ['--organization' => $publicId])
        ->expectsConfirmation(__('organizations.queue.confirm'), 'no')
        ->assertFailed();
    expect($this->pendingJobs())->toHaveCount(1);

    // Sin interacción (--no-interaction) la respuesta por defecto es «no»: nada se borra por accidente en un script.
    expect(Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--no-interaction' => true]))->not->toBe(0)
        ->and($this->pendingJobs())->toHaveCount(1);

    $this->artisan('organizations:purge-queue', ['--organization' => $publicId])
        ->expectsConfirmation(__('organizations.queue.confirm'), 'yes')
        ->assertSuccessful();
    expect($this->pendingJobs())->toBe([]);

    queueProbeJobAs(PP_A);
    $this->artisan('organizations:purge-queue', ['--organization' => $publicId, '--force' => true])->assertSuccessful();
    expect($this->pendingJobs())->toBe([]);
});

it('REQ-CORE-046 · el registro deja el actor (usuario del SO, host, instante UTC) y solo contadores', function () {
    queueProbeJobAs(PP_A);
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message;
    });

    Artisan::call('organizations:purge-queue', ['--organization' => ProbeData::organizationPublicId(PP_A), '--force' => true]);

    $entry = collect($logged)->first(fn ($m) => $m->message === 'queue.purge.organization');
    expect($entry->context)->toMatchArray(['event.category' => 'queue.purge.organization', 'jobs' => 1, 'failed_jobs' => 0, 'reserved_skipped' => 0, 'include_reserved' => false])
        ->and($entry->context['os_user'])->not->toBe('')
        ->and($entry->context['host'])->not->toBe('')
        ->and($entry->context['at'])->toEndWith('+00:00');
});

it('REQ-CORE-046 · los trabajos reservados por un worker se omiten (y se cuentan en la salida) salvo con --include-reserved', function () {
    queueProbeJobAs(PP_A);
    queueProbeJobAs(PP_A);
    DB::connection('pgsql_owner')->table('jobs')->where('id', $this->pendingJobs()[0]->id)->update(['reserved_at' => time()]);
    $publicId = ProbeData::organizationPublicId(PP_A);

    Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true]);
    expect($this->pendingJobs())->toHaveCount(1)
        ->and(Artisan::output())->toContain(__('organizations.queue.reserved_skipped', ['count' => 1]));

    Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true, '--include-reserved' => true]);
    expect($this->pendingJobs())->toBe([]);
});

it('REQ-CORE-046 · un payload reserializado con json_encode por defecto (barras y Unicode escapados) sigue emparejando', function () {
    $payload = json_encode(['uuid' => 'x', 'displayName' => 'App\\Jobs\\Ñandú/Prueba', 'data' => ['commandName' => 'App\\Jobs\\X'], 'organization_id' => PP_A]);
    expect($payload)->toContain('\\u00d1')->toContain('"organization_id":101');   // el escapado real, no el literal
    DB::connection('pgsql_owner')->table('jobs')->insert([['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]]);

    Artisan::call('organizations:purge-queue', ['--organization' => ProbeData::organizationPublicId(PP_A), '--force' => true]);

    expect($this->pendingJobs())->toBe([]);
});

it('REQ-CORE-046 · #57 · la purga es exhaustiva: payload no compacto, otro orden de claves, varias páginas, y cuenta lo no atribuible sin mostrar valores', function () {
    $owner = DB::connection('pgsql_owner');
    $row = fn (string $payload, int $n = 0) => ['queue' => 'default', 'payload' => $payload, 'attempts' => 0, 'available_at' => time(), 'created_at' => time() + $n];

    // Más de dos páginas de 500 filas: la mitad de A (no compactas, con espacios y otro orden), la otra mitad de B.
    $rows = [];
    for ($i = 0; $i < 1200; $i++) {
        $rows[] = $row($i % 2 === 0
            ? '{ "data" : {"x":'.$i.'} , "organization_id" :   101 ,"uuid":"a'.$i.'" }'
            : '{"uuid":"b'.$i.'","organization_id":202,"data":{"organization_id":101}}', $i);
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        $owner->table('jobs')->insert($chunk);
    }
    // No atribuibles: no JSON, JSON sin organization_id, organization_id como texto y un \u0000 que rompería un ::jsonb.
    $owner->table('jobs')->insert([
        $row('esto no es json'), $row('{"uuid":"n1","data":{}}'), $row('{"uuid":"n2","organization_id":"101"}'), $row('{"uuid":"n3","nota":"\u0000"}'),
    ]);
    insertFailedJob('{ "organization_id"  :101 }', 1);
    insertFailedJob('basura', 1);

    expect(Artisan::call('organizations:purge-queue', ['--organization' => ProbeData::organizationPublicId(PP_A), '--force' => true]))->toBe(0);

    $left = $this->pendingJobs();
    expect($left)->toHaveCount(600 + 4)
        ->and(array_filter(organizationsOf($left), fn ($o) => $o === PP_A))->toBe([])   // ninguna de A
        ->and(Artisan::output())->toContain(__('organizations.queue.unattributable', ['count' => 5]))   // 4 + 1 fallida
        ->and(Artisan::output())->not->toContain('esto no es json')->not->toContain('basura')
        ->and(remainingFailedUuids())->toHaveCount(1);   // la de basura (no atribuible) se conserva
});

it('REQ-CORE-045 · si un comando de la lista lanza, la conexión desviada se restaura al empezar el siguiente comando', function () {
    $this->app->extend('queue.failer', fn () => throw new RuntimeException('fallo forzado del proveedor de fallos'));

    expect(fn () => Artisan::call('queue:prune-failed', ['--hours' => 168]))->toThrow(RuntimeException::class);

    Artisan::call('inspire');   // cualquier comando fuera de la lista
    expect(config('queue.failed.database'))->toBe('pgsql')
        ->and(config('queue.batching.database'))->toBe('pgsql');
});

it('REQ-CORE-045 · queue:retry vuelve a encolar con la conexión de la aplicación y borra el fallo con la de plataforma (qué privilegios usa cada rol)', function () {
    inOrganization(PP_A, fn () => app(Dispatcher::class)->dispatch(new ProbeOrganizationJob('write-and-fail', 'P-RETRY')));
    $this->runWorker();
    $uuid = $this->failedJobs()[0]->uuid;

    expect(Artisan::call('queue:retry', ['id' => [$uuid]]))->toBe(0)
        ->and($this->failedJobs())->toBe([])
        ->and(organizationsOf($this->pendingJobs()))->toBe([PP_A]);
});

it('REQ-CORE-046 · sin --organization, con formato inválido o con un public_id inexistente falla sin borrar nada', function (?string $publicId) {
    queueProbeJobAs(PP_A);
    queueProbeJobAs(PP_B);

    $arguments = $publicId === null ? ['--force' => true] : ['--organization' => $publicId, '--force' => true];

    expect(Artisan::call('organizations:purge-queue', $arguments))->not->toBe(0)
        ->and($this->pendingJobs())->toHaveCount(2);
})->with([
    'sin la opción' => [null],
    'formato inválido' => ['no-es-un-ulid'],
    'inexistente (ULID válido)' => ['01K00000000000000000009999'],
]);

it('REQ-CORE-014 · REQ-CORE-045 · la línea de comando que el planificador lanza como subproceso poda con horarios_platform (proceso real de artisan)', function () {
    $old = insertFailedJob('{"organization_id":101}', 8);
    $recent = insertFailedJob('{"organization_id":101}', 1);
    insertBatch('lote-viejo', 8, 9);
    insertBatch('lote-reciente', 1, 2);

    // Las tareas de comando corren en un subproceso: allí no hay configuración del test, solo la de la aplicación.
    $commands = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => in_array($event->description, ['queue.prune-failed', 'queue.prune-batches'], true))
        ->map(fn ($event) => $event->command);
    expect($commands)->toHaveCount(2);

    foreach ($commands as $command) {
        $process = Process::fromShellCommandline($command, base_path());
        // `runningUnitTests()` (APP_ENV=testing) desactiva el reenvío de los eventos de comando, y el almacén de caché «array» de la suite no se admite fuera de ella.
        $process->setEnv(['APP_ENV' => 'local', 'CACHE_STORE' => 'redis']);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());
    }

    expect(remainingFailedUuids())->toBe([$recent])->not->toContain($old)
        ->and(remainingBatches())->toBe(['lote-reciente']);
});
