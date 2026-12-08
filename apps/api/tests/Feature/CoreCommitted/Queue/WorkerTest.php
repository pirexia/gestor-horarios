<?php

use App\Support\Organization\OrganizationContext;
use App\Support\Organization\TransactionAborted;
use App\Support\Queue\OrganizationQueue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Fixtures\Queue\ProbeJobLog;
use Tests\Fixtures\Queue\ProbeOrganizationJob;
use Tests\Fixtures\Queue\ProbePlatformJob;
use Tests\Fixtures\Queue\ProbeRawHandler;
use Tests\Support\ProbeData;

// Paso 0.7 · Gancho del worker y contrato de jobs (ADR-002 §7.2 y §7.3, DEC-39 A). Spec §11.6 y §11.10.
//
// Worker REAL en el proceso (`queue:work`, cola `database`), sin transacción exterior: el contexto y la transacción de
// cada job se abren y se confirman de verdad. Ver `RunsQueueWorker`.

const WK_A = ProbeData::ORG_A;
const WK_B = ProbeData::ORG_B;

/** Encola un trabajo con el contexto de la organización (el despacho va DENTRO de runFor: así lleva su organization_id). */
function dispatchAs(?int $organizationId, object $job): void
{
    $dispatch = fn () => app(Dispatcher::class)->dispatch($job);
    $organizationId === null ? $dispatch() : inOrganization($organizationId, $dispatch);
}

it('REQ-CORE-011 · el job corre con el contexto A del payload en PostgreSQL y en el servicio, y al terminar todo queda cerrado', function () {
    dispatchAs(WK_A, new ProbeOrganizationJob('record'));
    expect(json_decode($this->pendingJobs()[0]->payload, true)['organization_id'])->toBe(WK_A);

    expect($this->runWorker())->toBe(0);

    expect(ProbeJobLog::$runs)->toHaveCount(1)
        ->and(ProbeJobLog::$runs[0]['organization'])->toBe(WK_A)
        ->and(ProbeJobLog::$runs[0]['setting'])->toBe((string) WK_A)
        ->and(ProbeJobLog::$runs[0]['level'])->toBeGreaterThanOrEqual(1)
        ->and(ProbeJobLog::$runs[0]['prefix'])->toBe('horarios:o'.WK_A.':')
        ->and($this->pendingJobs())->toBe([])
        ->and($this->failedJobs())->toBe([])
        ->and(app(OrganizationContext::class)->hasContext())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0)
        ->and(DB::selectOne("select current_setting('app.organization_id', true) as v")->v ?? '')->toBe('');
});

it('REQ-CORE-011 · dos jobs seguidos, de A y de B, cada uno con su contexto y sin heredar el del anterior', function () {
    dispatchAs(WK_A, new ProbeOrganizationJob('record'));
    dispatchAs(WK_B, new ProbeOrganizationJob('record'));

    $this->runWorker();

    expect(array_column(ProbeJobLog::$runs, 'organization'))->toBe([WK_A, WK_B]);
});

it('REQ-CORE-011 · el borrado de la fila de jobs se confirma en la misma transacción que las escrituras del job (precisión DEC-39)', function () {
    $levels = [];
    DB::listen(function ($query) use (&$levels): void {
        if (str_starts_with($query->sql, 'delete from "jobs"')) {
            $levels[] = DB::transactionLevel();
        }
    });
    dispatchAs(WK_A, new ProbeOrganizationJob('write', 'P-ATOMICO'));

    $this->runWorker();

    // Dentro del runFor del gancho (nivel 1) más la transacción propia de deleteReserved (nivel 2). Sin el gancho, 1.
    expect($levels)->not->toBe([])->and(min($levels))->toBeGreaterThanOrEqual(2)
        ->and(ProbeData::platformRows('probe_parents', "code = 'P-ATOMICO'"))->toHaveCount(1)
        ->and($this->pendingJobs())->toBe([]);
});

it('REQ-CORE-011 · el failed() del job se ejecuta con el contexto A (precisión DEC-39)', function () {
    dispatchAs(WK_A, new ProbeOrganizationJob('write-and-fail', 'P-FALLO'));

    $this->runWorker();

    expect(ProbeJobLog::$failures)->toHaveCount(1)
        ->and(ProbeJobLog::$failures[0]['organization'])->toBe(WK_A)
        ->and(ProbeJobLog::$failures[0]['setting'])->toBe((string) WK_A);
});

it('REQ-CORE-039 · un job que escribe una fila y después lanza no deja la fila, registra el fallo y el contexto queda limpio', function () {
    dispatchAs(WK_A, new ProbeOrganizationJob('write-and-fail', 'P-REVERSION'));

    $this->runWorker();

    expect(ProbeData::platformRows('probe_parents', "code = 'P-REVERSION'"))->toBe([])
        ->and($this->failedJobs())->toHaveCount(1)
        ->and($this->pendingJobs())->toBe([])
        ->and(app(OrganizationContext::class)->hasContext())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0)
        ->and(inOrganization(WK_A, fn () => ProbeParent::query()->where('code', 'P-REVERSION')->count()))->toBe(0);
});

it('REQ-CORE-039 · control del harness: dos tests del mismo proceso registran su fallo en failed_jobs (WorkCommand registra sus listeners una vez por proceso)', function (int $round) {
    dispatchAs(WK_A, new ProbeOrganizationJob('write-and-fail', 'P-CONTROL-'.$round));

    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1);
})->with([1, 2]);

it('#95 · REQ-CORE-039 · un job que captura un error SQL y termina bien queda como fallido y no guarda nada', function (int $tries) {
    Log::spy();
    dispatchAs(WK_A, new ProbeOrganizationJob('write-and-swallow', 'P-ABORTADA'));

    $this->runWorker(tries: $tries);

    $failed = $this->failedJobs();
    expect(ProbeJobLog::$runs)->toHaveCount($tries)                     // se libera y se reintenta como cualquier fallo
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->exception)->toContain(TransactionAborted::class)
        ->and($this->pendingJobs())->toBe([])
        ->and(ProbeData::platformRows('probe_parents', "code = 'P-ABORTADA'"))->toBe([])
        ->and(ProbeJobLog::$failures)->toHaveCount(1)
        ->and(app(OrganizationContext::class)->hasContext())->toBeFalse()
        ->and(DB::transactionLevel())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message) => $message === OrganizationContext::ABORTED_CATEGORY
    )->times($tries);
})->with([1, 2]);

it('#95 · un job que captura el error SQL de una transacción anidada termina bien y guarda lo demás', function () {
    dispatchAs(WK_A, new ProbeOrganizationJob('write-and-swallow-in-savepoint', 'P-GUARDADA'));

    $this->runWorker();

    expect($this->failedJobs())->toBe([])
        ->and($this->pendingJobs())->toBe([])
        ->and(ProbeData::platformRows('probe_parents', "code = 'P-GUARDADA'"))->toHaveCount(1);
});

it('REQ-CORE-040 · un trabajo de organización encolado sin contexto no ejecuta handle() y falla sin reintentos aunque el worker use --tries=3', function () {
    Log::spy();
    dispatchAs(null, new ProbeOrganizationJob('write', 'P-SIN-ORG'));
    expect(json_decode($this->pendingJobs()[0]->payload, true)['organization_id'])->toBeNull();

    $this->runWorker(tries: 3);

    $failed = $this->failedJobs();
    expect(ProbeJobLog::$runs)->toBe([])                                   // handle() no se ejecutó
        ->and(ProbeData::platformRows('probe_parents', "code = 'P-SIN-ORG'"))->toBe([])
        ->and($this->pendingJobs())->toBe([])                              // no se liberó: sin reintentos
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->exception)->toContain('QueueContractViolation')
        ->and(ProbeJobLog::$failures)->toBe([]);                           // ni se deserializó para llamar a su failed()
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => $message === 'queue.job.contract_violation'
        && $context['event.category'] === 'queue.job.contract_violation' && ! array_key_exists('payload', $context))->once();
});

it('REQ-CORE-040 · un trabajo de la lista cerrada de plataforma se ejecuta sin contexto de organización', function () {
    dispatchAs(null, new ProbePlatformJob);

    $this->runWorker();

    expect(ProbeJobLog::$platform)->toHaveCount(1)
        ->and(ProbeJobLog::$platform[0]['hasContext'])->toBeFalse()
        ->and(ProbeJobLog::$platform[0]['user'])->toBe('horarios_platform')
        ->and(ProbeJobLog::$platform[0]['setting'] ?? '')->toBe('')
        ->and($this->failedJobs())->toBe([]);
});

it('REQ-CORE-040 · un trabajo encolado en crudo (manejador distinto del de la cola) falla sin ejecutarse, aunque lleve organization_id (precisión DEC-39)', function () {
    app('queue')->connection('database')->pushRaw(json_encode([
        'uuid' => (string) Str::uuid(), 'displayName' => 'crudo', 'job' => ProbeRawHandler::class.'@fire',
        'data' => [], 'organization_id' => WK_A,
    ]));

    $this->runWorker(tries: 3);

    expect(ProbeJobLog::$runs)->toBe([])
        ->and($this->pendingJobs())->toBe([])
        ->and($this->failedJobs())->toHaveCount(1)
        ->and($this->failedJobs()[0]->exception)->toContain('QueueContractViolation');
});

it('REQ-CORE-040 · si el manejador de la cola deja de ser el que aplica el contrato, ningún trabajo corre (fallo en cerrado)', function () {
    app()->bind(CallQueuedHandler::class, CallQueuedHandler::class);   // alguien lo rebinda
    dispatchAs(WK_A, new ProbeOrganizationJob('record'));

    $this->runWorker();

    expect(ProbeJobLog::$runs)->toBe([])
        ->and($this->failedJobs())->toHaveCount(1);
});

it('REQ-CORE-038 · con una transacción residual el worker se detiene con código distinto de cero, registra el evento y no toma el siguiente', function () {
    Log::spy();
    dispatchAs(WK_A, new ProbeOrganizationJob('leave-transaction'));
    dispatchAs(WK_A, new ProbeOrganizationJob('record'));

    $exit = app(Kernel::class)->handle(new StringInput('queue:work database --stop-when-empty --sleep=0 --tries=1'), new BufferedOutput);

    $modes = array_column(ProbeJobLog::$runs, 'mode');
    DB::rollBack(0);   // el job de prueba dejó la transacción abierta: la limpia el test, no el worker (REQ-CORE-053)

    expect($exit)->not->toBe(0)
        ->and($modes)->toBe(['leave-transaction'])                       // el segundo no llegó a tomarse
        ->and(count($this->pendingJobs()))->toBeGreaterThanOrEqual(1);   // y sigue en la cola
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message, array $context) => $message === OrganizationQueue::RESIDUAL_CATEGORY
        && $context['event.category'] === 'queue.worker.residual_context')->once();
});

it('REQ-CORE-056 · un trabajo de organización que intenta resolver pgsql_platform recibe la excepción de la guarda y no se abre la conexión', function () {
    DB::purge('pgsql_platform');   // la siembra de organizaciones la resolvió fuera del worker
    dispatchAs(WK_A, new ProbeOrganizationJob('platform'));

    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1);
    expect($this->failedJobs()[0]->exception)->toContain('PlatformConnectionForbidden');
});

it('REQ-CORE-056 · tras un job de plataforma que resolvió la conexión, el siguiente de organización que la pide también recibe la excepción (se purgó)', function () {
    DB::purge('pgsql_platform');
    dispatchAs(null, new ProbePlatformJob);
    dispatchAs(WK_A, new ProbeOrganizationJob('platform'));

    $this->runWorker();

    expect(ProbeJobLog::$platform)->toHaveCount(1)                       // el de plataforma sí la usó
        ->and(array_column(ProbeJobLog::$runs, 'mode'))->toBe(['platform'])
        ->and(array_key_exists('pgsql_platform', DB::getConnections()))->toBeFalse();
    expect($this->failedJobs())->toHaveCount(1);
    expect($this->failedJobs()[0]->exception)->toContain('PlatformConnectionForbidden');
});

it('REQ-CORE-056 · una conexión de plataforma ya resuelta ANTES del trabajo no la hereda el trabajo de organización: se purga al entrar (sec B3)', function () {
    expect(DB::connection('pgsql_platform')->selectOne('select current_user as u')->u)->toBe('horarios_platform');   // resuelta fuera del worker
    dispatchAs(WK_A, new ProbeOrganizationJob('platform'));

    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1);
    expect($this->failedJobs()[0]->exception)->toContain('PlatformConnectionForbidden');
});

it('REQ-CORE-073 · un trabajo de organización que intenta resolver pgsql_resolver recibe la excepción de la guarda y no se abre la conexión', function () {
    DB::purge('pgsql_resolver');
    dispatchAs(WK_A, new ProbeOrganizationJob('resolver'));

    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1);
    expect($this->failedJobs()[0]->exception)->toContain('PlatformConnectionForbidden');
    expect(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();
});

it('REQ-CORE-073 · una conexión del resolutor ya resuelta ANTES del trabajo no la hereda el trabajo de organización: se purga al entrar y al salir', function () {
    expect(DB::connection('pgsql_resolver')->selectOne('select current_user as u')->u)->toBe('horarios_resolver');   // resuelta fuera del worker
    dispatchAs(WK_A, new ProbeOrganizationJob('resolver'));

    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1);
    expect($this->failedJobs()[0]->exception)->toContain('PlatformConnectionForbidden');
});

it('REQ-CORE-040 · un payload cuyo commandName dice «plataforma» pero cuyo comando serializado es de organización falla sin ejecutarse y sin reintentos (sec B6)', function () {
    dispatchAs(null, new ProbeOrganizationJob('write', 'P-DISFRAZADO'));   // sin organización, para que solo lo salvase pasar por plataforma
    $row = $this->pendingJobs()[0];
    $payload = json_decode($row->payload, true);
    $payload['data']['commandName'] = ProbePlatformJob::class;
    DB::connection('pgsql_owner')->table('jobs')->where('id', $row->id)->update(['payload' => json_encode($payload)]);

    $this->runWorker(tries: 3);

    expect(ProbeJobLog::$runs)->toBe([])
        ->and(ProbeData::platformRows('probe_parents', "code = 'P-DISFRAZADO'"))->toBe([])
        ->and($this->pendingJobs())->toBe([])
        ->and($this->failedJobs())->toHaveCount(1)
        ->and($this->failedJobs()[0]->exception)->toContain('QueueContractViolation');
});
