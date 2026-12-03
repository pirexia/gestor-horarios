<?php

use App\Support\Queue\OrganizationPayload;
use App\Support\Queue\QueueContractViolation;
use Illuminate\Bus\UniqueLock;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Fixtures\Queue\ProbeBatches;
use Tests\Fixtures\Queue\ProbeEvent;
use Tests\Fixtures\Queue\ProbeNoteJob;
use Tests\Fixtures\Queue\ProbeOrganizationJob;
use Tests\Fixtures\Queue\ProbePlatformJob;
use Tests\Fixtures\Queue\ProbeQueuedListener;
use Tests\Fixtures\Queue\ProbeQueuedMail;
use Tests\Fixtures\Queue\ProbeQueuedNotification;
use Tests\Fixtures\Queue\ProbeUniqueJob;
use Tests\Support\ProbeData;

// Paso 0.7 · Contenido del payload y bloqueos de jobs únicos (ADR-002 §7.1, §7.4 y §8). Spec §11.6 y §11.7.

const PL_A = ProbeData::ORG_A;
const PL_B = ProbeData::ORG_B;

/** @return list<array<string, mixed>> payloads decodificados de `jobs` */
function jobPayloads(): array
{
    return array_map(fn (object $row) => json_decode($row->payload, true), DB::select('select payload from jobs order by id'));
}

/** Crea una fila de la tabla padre con el centinela de la organización y la devuelve. */
function noteRow(int $organizationId, string $sentinel): ProbeParent
{
    return inOrganization($organizationId, fn () => ProbeParent::query()->create([
        'public_id' => (string) Str::ulid(), 'code' => 'P-'.Str::random(6), 'secret_note' => $sentinel,
    ]));
}

it('REQ-CORE-042 · un job, un listener, un correo y una notificación encolados con el contexto A llevan organization_id de A en el primer nivel del payload', function () {
    Event::listen(ProbeEvent::class, ProbeQueuedListener::class);

    inOrganization(PL_A, function (): void {
        app(Dispatcher::class)->dispatch(new ProbeOrganizationJob('record'));
        Event::dispatch(new ProbeEvent);
        Mail::to('persona@example.com')->queue(new ProbeQueuedMail);
        Notification::route('mail', 'persona@example.com')->notify(new ProbeQueuedNotification);
    });

    $payloads = jobPayloads();
    $names = array_map(fn (array $p) => $p['data']['commandName'], $payloads);

    expect($payloads)->toHaveCount(4)
        ->and($names)->toContain(ProbeOrganizationJob::class, CallQueuedListener::class, SendQueuedMailable::class, SendQueuedNotifications::class);
    foreach ($payloads as $payload) {
        expect($payload['organization_id'])->toBe(PL_A);   // primer nivel, entero: no dentro de `data`
    }
});

it('REQ-CORE-042 · sin contexto el payload lleva organization_id null (y el worker lo rechazará, REQ-CORE-040); con B lleva el de B', function () {
    app(Dispatcher::class)->dispatch(new ProbeOrganizationJob('record'));
    inOrganization(PL_B, fn () => app(Dispatcher::class)->dispatch(new ProbeOrganizationJob('record')));

    $payloads = jobPayloads();

    expect(array_key_exists('organization_id', $payloads[0]))->toBeTrue()
        ->and($payloads[0]['organization_id'])->toBeNull()
        ->and($payloads[1]['organization_id'])->toBe(PL_B);
});

it('REQ-CORE-042 · el estampado está registrado, una sola vez, en cada arranque de la aplicación', function () {
    $callbacks = (new ReflectionProperty(Queue::class, 'createPayloadCallbacks'))->getValue();
    $stamps = array_filter($callbacks, fn ($callback) => $callback === [OrganizationPayload::class, 'stamp']);

    expect($stamps)->toHaveCount(1);
});

it('REQ-CORE-012 · un job construido a partir de una fila con el centinela no lo lleva en jobs.payload ni, al fallar, en failed_jobs.payload', function () {
    $row = noteRow(PL_A, ProbeData::SENTINEL_A);

    inOrganization(PL_A, fn () => app(Dispatcher::class)->dispatch(new ProbeNoteJob($row)));
    inOrganization(PL_A, fn () => app(Dispatcher::class)->dispatch(new ProbeNoteJob($row, fail: true)));

    $pending = DB::select('select * from jobs');
    expect($pending)->toHaveCount(2);
    foreach ($pending as $job) {
        expect(json_encode($job))->not->toContain(ProbeData::SENTINEL_A);
    }

    $this->runWorker();

    $failed = $this->failedJobs();
    expect($failed)->toHaveCount(1)                                   // el job con fail: true; el otro terminó bien
        ->and(json_encode($failed))->not->toContain(ProbeData::SENTINEL_A)
        ->and($failed[0]->payload)->toContain('ProbeNoteJob');       // y no es un falso verde: el payload existe
});

/** Texto de las filas de `job_batches` tal como se guardan y decodificado: con PostgreSQL, Laravel guarda `options` en base64. */
function batchText(): string
{
    $text = '';
    foreach (DB::select('select * from job_batches') as $row) {
        foreach ((array) $row as $value) {
            $text .= ' '.$value.' '.(base64_decode((string) $value, true) ?: '');
        }
    }

    return $text;
}

it('REQ-CORE-013 · un lote de jobs de prueba no guarda el centinela ni en su nombre ni en sus opciones, ni al terminar', function () {
    $row = noteRow(PL_A, ProbeData::SENTINEL_A);

    inOrganization(PL_A, fn () => ProbeBatches::forRow($row)->dispatch());

    $batches = DB::select('select * from job_batches');
    expect($batches)->toHaveCount(1)
        ->and($batches[0]->name)->toStartWith('lote-de-prueba-')
        ->and(batchText())->not->toContain(ProbeData::SENTINEL_A)
        ->and(json_encode($this->pendingJobs()))->not->toContain(ProbeData::SENTINEL_A);

    $this->runWorker();

    $after = DB::select('select * from job_batches');
    expect($after)->toHaveCount(1)
        ->and((int) $after[0]->pending_jobs)->toBe(0)
        ->and(batchText())->not->toContain(ProbeData::SENTINEL_A);
});

// --- Jobs únicos: el bloqueo vive en la caché de la organización (Redis real) ----------------------------------------

/** Libera a mano el bloqueo único de cada organización (los bloqueos viven en la conexión `default` de Redis, sin TTL corto). */
function releaseUniqueLocks(): void
{
    foreach ([PL_A, PL_B] as $organization) {
        inOrganization($organization, fn () => Cache::lock(UniqueLock::getKey(new ProbeUniqueJob))->forceRelease());
    }
    Cache::lock(UniqueLock::getKey(new ProbeUniqueJob))->forceRelease();   // platform:
}

it('REQ-CORE-042 · un job único o un lote de organización encolado sin contexto se rechaza al despachar (sec B4); uno de plataforma o con contexto, no', function () {
    $row = noteRow(PL_A, ProbeData::SENTINEL_A);

    expect(fn () => app(Dispatcher::class)->dispatch(new ProbeUniqueJob))->toThrow(QueueContractViolation::class)
        ->and(fn () => ProbeBatches::forRow($row)->dispatch())->toThrow(QueueContractViolation::class)
        ->and(DB::select('select id from jobs'))->toBe([]);

    app(Dispatcher::class)->dispatch(new ProbePlatformJob);   // plataforma sin contexto: admitido
    inOrganization(PL_A, fn () => app(Dispatcher::class)->dispatch(new ProbeOrganizationJob('record')));

    expect(jobPayloads())->toHaveCount(2);
});

describe('jobs únicos', function () {
    beforeEach(function () {
        config(['cache.default' => 'redis', 'cache.limiter' => 'redis']);
        Cache::forgetDriver();
        app()->forgetInstance('cache.store');
        app()->forgetInstance(RateLimiter::class);
        expect((int) Redis::connection('cache')->client()->getDbNum())->toBe(15);   // nunca vaciar otra base por un error de configuración
        Redis::connection('cache')->flushdb();
        releaseUniqueLocks();
    });

    afterEach(function () {
        releaseUniqueLocks();
    });

    it('REQ-CORE-017 · el mismo identificador único en A y en B se encola en los dos; dos veces en A, solo una', function () {
        inOrganization(PL_A, function (): void {
            ProbeUniqueJob::dispatch();
            ProbeUniqueJob::dispatch();   // misma organización: rechazado
        });
        inOrganization(PL_B, function (): void {
            ProbeUniqueJob::dispatch();
        });

        $organizations = array_map(fn (array $p) => $p['organization_id'], jobPayloads());
        expect($organizations)->toBe([PL_A, PL_B]);
    });

    it('REQ-CORE-017 · tras procesarse el job único de A, un nuevo encolado con la misma clave en A se acepta (el bloqueo se liberó con el prefijo de A, no con platform:) (precisión DEC-39)', function () {
        inOrganization(PL_A, function (): void {
            ProbeUniqueJob::dispatch();
        });
        expect(DB::select('select id from jobs'))->toHaveCount(1);

        $this->runWorker();
        expect($this->pendingJobs())->toBe([]);

        inOrganization(PL_A, function (): void {
            ProbeUniqueJob::dispatch();
        });

        expect(DB::select('select id from jobs'))->toHaveCount(1);
    });
});
