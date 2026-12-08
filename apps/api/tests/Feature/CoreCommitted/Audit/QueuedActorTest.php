<?php

use App\Http\Middleware\ResolveOrganization;
use App\Support\Audit\AuditExecution;
use App\Support\Queue\ResidualOrganizationContext;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RunsQueueWorker;
use Tests\Fixtures\Http\TestingAuditActorState;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Queue\AuditProbeJob;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · INV-003 · Actor y correlación en los trabajos en cola, con worker real (INV-012, INV-015). REQ-CORE-089 y
// 087; spec 0.9 DEC-102; ADR-004 §6. Tabla de fixtures: audit_probe_items.

uses(RunsQueueWorker::class);

const QA_A = OrganizationData::ORG_A;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
});

/** Encola desde una petición HTTP del usuario dado y devuelve su `X-Request-Id`. */
function dispatchFromRequest(?int $userId, bool $fail = false): string
{
    app(TestingOrganizationState::class)->set(QA_A);
    app(TestingAuditActorState::class)->set($userId);
    Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class])->post('/audit-jobs', function () use ($fail) {
        AuditProbeJob::dispatch($fail);

        return response()->noContent();
    });

    $requestId = test()->postJson('/api/_testing/audit-jobs')->assertNoContent()->headers->get('X-Request-Id');
    // En el worker no hay usuario de petición: solo lo que viaja en el trabajo.
    app(TestingAuditActorState::class)->set(null);

    return (string) $requestId;
}

/** @param  Closure(array<string, mixed>): array<string, mixed>  $change */
function rewritePayload(Closure $change): void
{
    $row = DB::table('jobs')->first();
    DB::table('jobs')->where('id', $row->id)->update(['payload' => json_encode($change(json_decode($row->payload, true)))]);
}

it('REQ-CORE-089 · INV-003 · el trabajo registra el actor y el request_id de quien lo encoló, con origen queue', function () {
    $requestId = dispatchFromRequest(4242);

    $payload = json_decode(DB::table('jobs')->value('payload'), true);
    expect($payload['audit_actor_user_id'])->toBe(4242)->and($payload['audit_request_id'])->toBe($requestId);

    $this->runWorker();

    expect($this->failedJobs())->toBe([])
        ->and(AuditData::last(QA_A))->toMatchArray(['actor_type' => 'usuario', 'actor_user_id' => 4242, 'request_id' => $requestId])
        ->and(AuditData::last(QA_A)['context']['origin'])->toBe('queue')
        ->and(app(AuditExecution::class)->inJob())->toBeFalse();
});

it('REQ-CORE-089 · failed() se ejecuta con el mismo actor y la misma correlación', function () {
    $requestId = dispatchFromRequest(4242, fail: true);

    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1)
        ->and(AuditData::last(QA_A))->toMatchArray(['actor_user_id' => 4242, 'request_id' => $requestId]);
});

it('REQ-CORE-089 · un payload sin actor ni correlación (encolado por la versión anterior) o mal formado se ejecuta como sistema con un request_id nuevo', function (Closure $change) {
    $requestId = dispatchFromRequest(4242);
    rewritePayload($change);

    $this->runWorker();

    $row = AuditData::last(QA_A);
    expect($this->failedJobs())->toBe([])
        ->and($row)->toMatchArray(['actor_type' => 'sistema', 'actor_user_id' => null])
        ->and($row['request_id'])->toMatch('/^[0-7][0-9a-hjkmnp-tv-z]{25}$/')->not->toBe($requestId);
})->with([
    'sin las claves' => [fn (array $p) => array_diff_key($p, ['audit_actor_user_id' => 1, 'audit_request_id' => 1])],
    'mal formadas' => [fn (array $p) => ['audit_actor_user_id' => '4242', 'audit_request_id' => 'NO-ES-ULID'] + $p],
]);

it('REQ-CORE-089 · el worker se detiene si entre dos trabajos queda una ejecución de trabajo abierta', function () {
    expect(fn () => app(AuditExecution::class)->runJob(1, null, fn () => event(new Looping('database', 'default'))))
        ->toThrow(ResidualOrganizationContext::class);
});

it('REQ-CORE-087 · si la auditoría falla, el trabajo falla y no deja ni el cambio ni la fila', function () {
    dispatchFromRequest(4242);
    $this->travelTo('2030-06-01 10:00:00+00');

    $this->runWorker();

    expect($this->failedJobs())->toHaveCount(1)
        ->and(inOrganization(QA_A, fn () => DB::table('audit_probe_items')->count()))->toBe(0)
        ->and(AuditData::rows(QA_A))->toBe([]);
});
