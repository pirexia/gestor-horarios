<?php

use App\Support\Organization\ActiveOrganizations;
use App\Support\Organization\ActiveOrganizationsUnavailable;
use App\Support\Organization\DatabaseActiveOrganizations;
use App\Support\Organization\OrganizationContext;
use App\Support\Queue\OrganizationDispatcher;
use App\Support\Queue\OrganizationDispatchFailed;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Fixtures\Queue\ProbeJobLog;
use Tests\Fixtures\Queue\ProbeOrganizationJob;
use Tests\Support\ProbeData;
use Tests\TestCase;

// Paso 0.7 · Recorrido de organizaciones y tarea programada por organización (ADR-002 §6.2, DEC-34, DEC-36).
// Spec §11.8 (REQ-CORE-010 y 019) y §11.10. Worker real en el proceso, sin transacción exterior (RunsQueueWorker).

/** Organizaciones de sonda de la suite, en orden. */
const SD_ORGS = [ProbeData::ORG_A, ProbeData::ORG_B];

/** Pone en `pgsql_platform` las credenciales de `horarios_app` (sin BYPASSRLS): lo que pasaría si el planificador no recibiese las suyas. */
function platformConnectionAsApp(): void
{
    config([
        'database.connections.pgsql_platform.username' => config('database.connections.pgsql.username'),
        'database.connections.pgsql_platform.password' => config('database.connections.pgsql.password'),
    ]);
    DB::purge('pgsql_platform');
}

/** @return list<int> organization_id estampado de cada fila pendiente de `jobs`, en orden */
function pendingOrganizationIds(object $test): array
{
    return array_map(fn (object $row): ?int => json_decode($row->payload, true)['organization_id'], $test->pendingJobs());
}

it('REQ-CORE-010 · el recorrido con credenciales sin BYPASSRLS falla con un error tipado y no despacha nada', function () {
    platformConnectionAsApp();

    expect(fn () => app(OrganizationDispatcher::class)->dispatchForEach(fn () => new ProbeOrganizationJob('record')))
        ->toThrow(ActiveOrganizationsUnavailable::class, 'BYPASSRLS')
        ->and($this->pendingJobs())->toBe([]);
});

it('REQ-CORE-010 · el recorrido con horarios_platform despacha un job por organización con su organization_id y sin leer datos de organización', function () {
    $touched = [];
    DB::listen(function ($query) use (&$touched): void {
        if (preg_match('/probe_(parents|children)/', $query->sql)) {
            $touched[] = $query->sql;
        }
    });

    $count = app(OrganizationDispatcher::class)->dispatchForEach(fn () => new ProbeOrganizationJob('record'));

    expect($count)->toBe(2)
        ->and(pendingOrganizationIds($this))->toBe(SD_ORGS)
        ->and($touched)->toBe([])
        ->and(app(OrganizationContext::class)->hasContext())->toBeFalse();
});

it('REQ-CORE-010 · el enumerador de la aplicación, con credenciales sin BYPASSRLS, deniega con el error tipado, no devuelve cero organizaciones', function () {
    $this->app->bind(ActiveOrganizations::class, DatabaseActiveOrganizations::class);
    platformConnectionAsApp();

    expect(fn () => app(ActiveOrganizations::class)->ids())->toThrow(ActiveOrganizationsUnavailable::class, 'BYPASSRLS')
        ->and(fn () => app(OrganizationDispatcher::class)->dispatchForEach(fn () => new ProbeOrganizationJob('record')))->toThrow(ActiveOrganizationsUnavailable::class)
        ->and($this->pendingJobs())->toBe([]);
});

it('REQ-CORE-010 · un fallo al despachar a una organización no impide el reparto a las demás y se notifica al final', function () {
    $calls = 0;
    $makeJob = function () use (&$calls): ProbeOrganizationJob {
        if (++$calls === 1) {
            throw new RuntimeException('fallo de prueba al construir el job');
        }

        return new ProbeOrganizationJob('record');
    };

    expect(fn () => app(OrganizationDispatcher::class)->dispatchForEach($makeJob))->toThrow(OrganizationDispatchFailed::class)
        ->and(pendingOrganizationIds($this))->toBe([ProbeData::ORG_B])
        ->and(app(OrganizationContext::class)->hasContext())->toBeFalse();
});

it('REQ-CORE-019 · la tarea programada despacha un job por organización con horarios_platform y el worker lo ejecuta con horarios_app y el contexto de cada una', function () {
    $task = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === TestCase::PROBE_SCHEDULED_TASK);
    expect($task)->toBeInstanceOf(CallbackEvent::class);

    $task->run($this->app);

    expect(pendingOrganizationIds($this))->toBe(SD_ORGS)
        ->and(ProbeJobLog::$runs)->toBe([]);   // despachar no ejecuta: lo hace el worker

    expect($this->runWorker())->toBe(0)
        ->and(array_column(ProbeJobLog::$runs, 'organization'))->toBe(SD_ORGS)
        ->and(array_column(ProbeJobLog::$runs, 'setting'))->toBe(array_map('strval', SD_ORGS))
        ->and($this->pendingJobs())->toBe([])
        ->and($this->failedJobs())->toBe([])
        ->and(DB::selectOne('select current_user as u')->u)->toBe('horarios_app');
});

it('REQ-CORE-010 · el registro de un fallo de despacho lleva el SQLSTATE de una QueryException y NUNCA su mensaje', function () {
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message.json_encode($message->context);
    });
    $makeJob = fn () => throw new QueryException('pgsql', 'insert into x values (?)', ['valor-secreto'], new PDOException('DETAIL: Key (code)=(valor-secreto) already exists', 23505));

    expect(fn () => app(OrganizationDispatcher::class)->dispatchForEach($makeJob))->toThrow(OrganizationDispatchFailed::class);

    $log = implode('', $logged);
    expect($log)->toContain('queue.dispatch.organization_failed')->toContain('"sqlstate":"23505"')
        ->and($log)->not->toContain('valor-secreto')->not->toContain('DETAIL');
});
