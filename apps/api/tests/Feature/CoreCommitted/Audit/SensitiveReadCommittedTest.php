<?php

use App\Http\Middleware\ResolveOrganization;
use App\Support\Audit\AuditRecorder;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\TestingAuditActorState;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Modules\Auditoria\Infrastructure\AuditoriaAudit;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · INV-003 · Lectura sensible con transacciones REALES: sin fila `read` confirmada no sale el dato (INV-015).
// REQ-CORE-091 y 087; spec 0.9 §5.4.3 y §11.1; ADR-004 §8. Tabla de fixtures: audit_probe_items. Valores sintéticos.

const SC_A = OrganizationData::ORG_A;

const SC_SENTINEL = 'CENTINELA-SINTETICO-SENSIBLE';

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    app(TestingOrganizationState::class)->set(SC_A);
    app(TestingAuditActorState::class)->set(4242);
    $this->item = inOrganization(SC_A, fn () => AuditItem::query()->create(['name' => 'De A', 'sensitive_note' => SC_SENTINEL]));
});

/** Ruta de prueba que registra la lectura, lee el dato y después hace lo que diga `$then`. */
function readThen(Closure $then): void
{
    $id = test()->item->getKey();
    Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class])->get('/read-then', function () use ($id, $then) {
        $item = AuditItem::query()->findOrFail($id);
        app(AuditRecorder::class)->recordRead($item, AuditoriaAudit::PURPOSE);

        return $then($item->sensitive_note);
    });
}

it('REQ-CORE-091 · si la fila read no se puede escribir, error sin el dato', function () {
    $this->travelTo('2030-06-01 10:00:00+00');   // sin partición

    $response = $this->getJson("/api/_testing/audit/items/{$this->item->public_id}/sensitive")->assertInternalServerError();

    $this->travelBack();
    expect($response->getContent())->not->toContain(SC_SENTINEL)->and(AuditData::events(SC_A))->toBe(['created']);
});

it('REQ-CORE-091 · la fila read queda confirmada cuando la respuesta sale', function () {
    $this->getJson("/api/_testing/audit/items/{$this->item->public_id}/sensitive")->assertOk();

    expect(DB::transactionLevel())->toBe(0)->and(AuditData::events(SC_A))->toBe(['created', 'read']);
});

it('REQ-CORE-091 · si la transacción no se puede confirmar, error sin el dato y sin fila', function () {
    readThen(function (string $value) {
        try {
            DB::statement('select 1 / 0');
        } catch (QueryException) {
            // capturada: la transacción queda abortada
        }

        return response()->json(['data' => $value]);
    });

    $response = $this->getJson('/api/_testing/read-then')->assertInternalServerError();

    expect($response->getContent())->not->toContain(SC_SENTINEL)->and(AuditData::events(SC_A))->toBe(['created']);
});

it('REQ-CORE-091 · una respuesta de éxito de una petición que se revierte se descarta: el dato no sale sin su fila', function () {
    readThen(fn (string $value) => throw new HttpResponseException(response()->json(['data' => $value])));

    $response = $this->getJson('/api/_testing/read-then')->assertInternalServerError();

    expect($response->getContent())->not->toContain(SC_SENTINEL)->and(AuditData::events(SC_A))->toBe(['created']);
});

it('REQ-CORE-091 · una petición que falla después de leer conserva su respuesta de error', function () {
    readThen(fn (string $value) => abort(409));

    $response = $this->getJson('/api/_testing/read-then')->assertConflict();

    expect($response->getContent())->not->toContain(SC_SENTINEL)->and(AuditData::events(SC_A))->toBe(['created']);
});

it('REQ-CORE-091 · INV-001 · sobre Redis, el contador del cupo queda bajo el prefijo de la organización', function () {
    config()->set('cache.default', 'redis');
    config()->set('cache.limiter', 'redis');
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    app()->forgetInstance(RateLimiter::class);
    $redis = Redis::connection('cache');
    expect((int) $redis->client()->getDbNum())->toBe(15);   // solo la base de tests
    $redis->flushdb();
    config()->set('audit.read_quota_per_minute', 1);
    $url = "/api/_testing/audit/items/{$this->item->public_id}/sensitive";

    $this->getJson($url)->assertOk();
    $this->getJson($url)->assertTooManyRequests();

    expect((int) $redis->exists('horarios:o'.SC_A.':audit-read:o'.SC_A.':u4242'))->toBe(1)
        ->and((int) $redis->exists('horarios:platform:audit-read:o'.SC_A.':u4242'))->toBe(0);
    $redis->flushdb();
});
