<?php

use App\Http\Middleware\ResolveOrganization;
use App\Support\Organization\OrganizationContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\RunsQueueWorker;
use Tests\Fixtures\Http\ProbeFailingController;
use Tests\Fixtures\Http\ProbeRenderableException;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Fixtures\Queue\AuditProbeJob;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · Issue #96 · REQ-CORE-051 · La transacción de la petición se revierte si se lanzó cualquier excepción o la
// respuesta es 5xx; un 4xx devuelto con `return` confirma. Transacciones y cola `database` REALES (INV-015).

uses(RunsQueueWorker::class);

const RR_A = OrganizationData::ORG_A;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    app(TestingOrganizationState::class)->set(RR_A);
});

/** Registra `POST api/_testing/{uri}` bajo el middleware de organización. */
function rollbackRoute(string $uri, mixed $action, array $middleware = []): void
{
    Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class, ...$middleware])->post('/'.$uri, $action);
}

/** Escribe una fila (con su auditoría) y encola un trabajo, como haría un endpoint antes de fallar. */
function writeAndDispatch(): void
{
    AuditItem::query()->create(['name' => 'parcial']);
    AuditProbeJob::dispatch();
}

/** @return array{items: list<string>, audit: int, jobs: int} lo confirmado */
function committedState(): array
{
    return [
        'items' => inOrganization(RR_A, fn () => DB::table('audit_probe_items')->orderBy('id')->pluck('name')->all()),
        'audit' => count(AuditData::events(RR_A)),
        'jobs' => DB::table('jobs')->count(),
    ];
}

const RR_NOTHING = ['items' => [], 'audit' => 0, 'jobs' => 0];

const RR_EVERYTHING = ['items' => ['parcial'], 'audit' => 1, 'jobs' => 1];

dataset('excepciones', [
    '500 por excepción cualquiera' => [fn () => new RuntimeException('x'), 500],
    '422 de validación' => [fn () => ValidationException::withMessages(['campo' => 'validation.required']), 422],
    '401' => [fn () => new AuthenticationException, 401],
    '403' => [fn () => new AuthorizationException, 403],
    '404 de modelo' => [fn () => new ModelNotFoundException, 404],
    'abort(409)' => [fn () => new HttpException(409), 409],
]);

it('#96 · REQ-CORE-051 · si la petición lanza, no quedan ni la escritura, ni su auditoría, ni el trabajo encolado', function (Closure $exception, int $status) {
    rollbackRoute('boom', function () use ($exception) {
        writeAndDispatch();

        throw $exception();
    });

    $this->postJson('/api/_testing/boom')->assertStatus($status);

    expect(committedState())->toBe(RR_NOTHING)
        ->and(DB::transactionLevel())->toBe(0)
        ->and(app(OrganizationContext::class)->hasContext())->toBeFalse();
})->with('excepciones');

it('#96 · REQ-CORE-051 · la respuesta no cambia (código, cuerpo y cabeceras) respecto a la misma ruta sin transacción', function (Closure $exception) {
    config(['app.debug' => false]);   // en depuración el cuerpo lleva la traza, que sí pasa por el middleware
    $action = function () use ($exception) {
        throw $exception();
    };
    rollbackRoute('con', $action);
    Route::prefix('api/_testing')->middleware(['api'])->post('/sin', $action);

    $snapshot = function (string $uri): array {
        $response = $this->postJson('/api/_testing/'.$uri);
        $headers = $response->headers->all();
        unset($headers['date'], $headers['x-request-id']);

        return [$response->getStatusCode(), $response->getContent(), $headers];
    };

    expect($snapshot('con'))->toBe($snapshot('sin'));
})->with([
    'validación' => [fn () => ValidationException::withMessages(['campo' => 'validation.required'])],
    'abort con cabeceras' => [fn () => new HttpException(429, '', null, ['Retry-After' => '30'])],
    'respuesta propia' => [fn () => new ProbeRenderableException],
]);

it('#96 · la excepción se sigue registrando una sola vez y la señal interna de reversión no se registra', function () {
    Exceptions::fake();
    rollbackRoute('boom', function () {
        throw new RuntimeException('original');
    });

    $this->postJson('/api/_testing/boom')->assertInternalServerError();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'original');
    Exceptions::assertReportedCount(1);
});

it('#96 · REQ-CORE-051 · una respuesta 5xx devuelta sin excepción revierte', function (int $status) {
    rollbackRoute('devuelve', function () use ($status) {
        writeAndDispatch();

        return response()->json(['data' => 'mal'], $status);
    });

    $this->postJson('/api/_testing/devuelve')->assertStatus($status)->assertExactJson(['data' => 'mal']);

    expect(committedState())->toBe(RR_NOTHING);
})->with([500, 503]);

it('#96 · REQ-CORE-051 · un 2xx, 3xx o 4xx devuelto con return, sin excepción, confirma', function (int $status) {
    rollbackRoute('devuelve', function () use ($status) {
        writeAndDispatch();

        return response()->json(['data' => 'devuelto'], $status);
    });

    $this->postJson('/api/_testing/devuelve')->assertStatus($status);

    expect(committedState())->toBe(RR_EVERYTHING);
})->with([201, 302, 404, 422, 499]);

it('#96 · REQ-CORE-051 · HttpResponseException desde una closure (abort con respuesta) revierte y responde lo mismo', function () {
    rollbackRoute('boom', function () {
        writeAndDispatch();

        abort(response()->json(['data' => 'rechazado'], 409));
    });

    $this->postJson('/api/_testing/boom')->assertConflict()->assertExactJson(['data' => 'rechazado']);

    expect(committedState())->toBe(RR_NOTHING);
});

it('#96 · REQ-CORE-051 · HttpResponseException desde un controlador o su FormRequest revierte', function (string $method, int $status) {
    rollbackRoute('boom', [ProbeFailingController::class, $method]);

    $this->postJson('/api/_testing/boom')->assertStatus($status)->assertExactJson(['data' => 'rechazado']);

    expect(committedState())->toBe(RR_NOTHING);
})->with([['throwResponse', 409], ['formRequest', 422]]);

it('#96 · REQ-CORE-051 · una excepción renderizada como respuesta de Symfony, sin marca del pipeline, revierte', function () {
    rollbackRoute('boom', function () {
        writeAndDispatch();

        throw new ProbeRenderableException;
    });

    $this->postJson('/api/_testing/boom')->assertConflict()->assertHeader('X-Probe', 'si');

    expect(committedState())->toBe(RR_NOTHING);
});

it('#96 · REQ-CORE-051 · una excepción de un middleware posterior revierte lo escrito antes de ella', function () {
    Route::aliasMiddleware('probe.write-then-fail', ProbeWriteThenFail::class);
    rollbackRoute('boom', fn () => response()->noContent(), ['probe.write-then-fail']);

    $this->postJson('/api/_testing/boom')->assertForbidden();

    expect(committedState())->toBe(RR_NOTHING);
});

final class ProbeWriteThenFail
{
    public function handle(mixed $request, Closure $next): never
    {
        writeAndDispatch();

        throw new AuthorizationException;
    }
}

it('#96 · REQ-CORE-051 · dentro de otra transacción solo se revierte el punto de guardado de la petición', function () {
    rollbackRoute('boom', function () {
        writeAndDispatch();

        throw new RuntimeException('x');
    });

    inOrganization(RR_A, function (): void {
        AuditItem::query()->create(['name' => 'exterior']);

        $this->postJson('/api/_testing/boom')->assertInternalServerError();

        expect(DB::selectOne("select current_setting('app.organization_id', true) as v")->v)->toBe((string) RR_A)
            ->and(DB::transactionLevel())->toBe(1);
        AuditItem::query()->create(['name' => 'después']);
    });

    expect(committedState())->toBe(['items' => ['exterior', 'después'], 'audit' => 2, 'jobs' => 0]);
});

it('#96 · una excepción capturada por el propio código no hace fallar la petición', function () {
    rollbackRoute('capturada', function () {
        writeAndDispatch();

        try {
            inOrganization(RR_A, function (): void {
                AuditItem::query()->create(['name' => 'interior']);

                throw new RuntimeException('x');
            });
        } catch (RuntimeException) {
            // el runFor() anidado ya revirtió su punto de guardado
        }

        return response()->noContent();
    });

    $this->postJson('/api/_testing/capturada')->assertNoContent();

    expect(committedState())->toBe(RR_EVERYTHING);
});

it('#96 · #95 · con la transacción abortada, una petición que ya revierte conserva su respuesta de error', function () {
    rollbackRoute('abortada', function () {
        writeAndDispatch();

        try {
            DB::statement('select 1 / 0');
        } catch (QueryException) {
            throw ValidationException::withMessages(['campo' => 'validation.unique']);
        }
    });

    $this->postJson('/api/_testing/abortada')->assertUnprocessable()->assertJsonValidationErrors('campo');

    expect(committedState())->toBe(RR_NOTHING);
});

it('#96 · REQ-CORE-051 · INV-003 · una respuesta 2xx o 3xx de una petición revertida, sin lectura sensible, mantiene el estado y deja un critical estructurado sin datos', function (int $status) {
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logged): void {
        if ($event->level === 'critical') {
            $logged->append([$event->message, $event->context]);
        }
    });
    rollbackRoute('boom', function () use ($status) {
        writeAndDispatch();

        abort(response()->json(['data' => 'aceptado'], $status));
    });

    $this->postJson('/api/_testing/boom')->assertStatus($status)->assertExactJson(['data' => 'aceptado']);

    expect(committedState())->toBe(RR_NOTHING)
        ->and($logged->getArrayCopy())->toBe([[ResolveOrganization::ROLLED_BACK_SUCCESS_CATEGORY, ['event.category' => 'audit.success_response_rolled_back']]]);
})->with([200, 201, 302]);

it('#96 · REQ-CORE-051 · un rechazo (4xx) de una petición revertida no deja ese critical', function () {
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logged): void {
        if ($event->level === 'critical') {
            $logged->append($event->message);
        }
    });
    rollbackRoute('boom', function () {
        abort(response()->json(['data' => 'rechazado'], 409));
    });

    $this->postJson('/api/_testing/boom')->assertConflict();

    expect($logged)->toHaveCount(0);
});
