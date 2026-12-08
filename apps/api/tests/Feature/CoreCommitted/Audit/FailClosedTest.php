<?php

use App\Http\Middleware\ResolveOrganization;
use App\Support\Audit\AuditRecorder;
use App\Support\Audit\AuditUnavailable;
use App\Support\Organization\OrganizationContext;
use App\Support\Organization\TransactionAborted;
use App\Support\Queue\Failed\SanitizedExceptionReporter;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · INV-003 · Fallo en cerrado, con transacciones REALES (INV-015). REQ-CORE-087; spec 0.9 DEC-98; ADR-004 §4.
// El fallo de la fila se provoca viajando a 2030, que no tiene partición. Tabla de fixtures: audit_probe_items.

const FC_A = OrganizationData::ORG_A;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    $this->item = inOrganization(FC_A, fn () => AuditItem::query()->create(['name' => 'Original']));
});

/** @return list<string> nombres confirmados en la tabla */
function committedNames(): array
{
    return inOrganization(FC_A, fn () => DB::table('audit_probe_items')->orderBy('id')->pluck('name')->all());
}

it('REQ-CORE-087 · INV-003 · si la fila de auditoría no se puede escribir, el alta, el cambio y el borrado fallan y no se confirma nada', function (string $operation) {
    $this->travelTo('2030-06-01 10:00:00+00');

    expect(fn () => inOrganization(FC_A, fn () => match ($operation) {
        'create' => AuditItem::query()->create(['name' => 'Nuevo']),
        'update' => $this->item->update(['name' => 'Cambiado']),
        'delete' => $this->item->delete(),
        'forceDelete' => $this->item->forceDelete(),
        'explicit' => tap($this->item, function (AuditItem $item): void {
            $item->getConnection()->table('audit_probe_items')->where('id', $item->getKey())->update(['name' => 'Cambiado']);
            app(AuditRecorder::class)->record($item, 'fixture.published');
        }),
    }))->toThrow(QueryException::class);

    expect(committedNames())->toBe(['Original'])
        ->and(inOrganization(FC_A, fn () => DB::table('audit_probe_items')->whereNull('deleted_at')->count()))->toBe(1)
        ->and(AuditData::events(FC_A))->toBe(['created']);
})->with(['create', 'update', 'delete', 'forceDelete', 'explicit']);

it('REQ-CORE-087 · el fallo queda en el registro técnico con la clase y el SQLSTATE, sin valores', function () {
    $this->travelTo('2030-06-01 10:00:00+00');
    Log::spy();

    expect(fn () => inOrganization(FC_A, fn () => AuditItem::query()->create(['name' => 'valor-centinela'])))->toThrow(QueryException::class);

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => $message === 'audit.write_failed'
            && $context === ['event.category' => 'audit.write_failed', 'exception' => QueryException::class, 'sqlstate' => '23514']
    );
});

it('REQ-CORE-087 · #95 · capturar la excepción dentro de la transacción no confirma el cambio y runFor() lanza', function () {
    $this->travelTo('2030-06-01 10:00:00+00');

    expect(fn () => inOrganization(FC_A, function (): void {
        try {
            $this->item->update(['name' => 'Cambiado sin rastro']);
        } catch (QueryException) {
            // quien captura no consigue confirmar: la transacción de PostgreSQL está abortada
        }
    }))->toThrow(TransactionAborted::class);

    $this->travelBack();
    expect(committedNames())->toBe(['Original']);
});

it('REQ-CORE-087 · en una retrollamada afterCommit no hay transacción: escribir un auditable lanza y no escribe', function () {
    $caught = null;

    inOrganization(FC_A, function () use (&$caught): void {
        DB::afterCommit(function () use (&$caught): void {
            try {
                AuditItem::query()->create(['name' => 'Tras confirmar']);
            } catch (Throwable $e) {
                $caught = $e;
            }
        });
    });

    expect($caught)->toBeInstanceOf(AuditUnavailable::class)->and(committedNames())->toBe(['Original']);
});

it('REQ-CORE-087 · escribir un auditable por una conexión que no es la del contexto lanza antes de escribir', function () {
    expect(fn () => inOrganization(FC_A, fn () => $this->item->setConnection('pgsql_owner')->update(['name' => 'Por otra conexión'])))
        ->toThrow(AuditUnavailable::class)
        ->and(committedNames())->toBe(['Original']);
});

/** Provoca un error SQL y lo descarta: la transacción en curso queda abortada. */
function swallowSqlError(): void
{
    try {
        DB::statement('select 1 / 0');
    } catch (QueryException) {
        // capturada y descartada
    }
}

function currentOrganizationSetting(): string
{
    return (string) DB::selectOne("select current_setting('app.organization_id', true) as v")->v;
}

// H-03 del ADR-004, issue #95 · `runFor()` nunca devuelve con éxito si su transacción quedó abortada: PostgreSQL
// convertiría el COMMIT en ROLLBACK sin que PDO avise.

it('#95 · REQ-CORE-087 · tras capturar un error SQL dentro de runFor(), runFor() lanza y no se ha guardado nada', function () {
    Log::spy();

    expect(fn () => inOrganization(FC_A, function (): string {
        AuditItem::query()->create(['name' => 'valor-centinela']);
        swallowSqlError();

        return 'guardado';
    }))->toThrow(function (TransactionAborted $e): void {
        expect($e->getPrevious())->toBeNull()->and($e->getMessage())->not->toContain('select')->not->toContain('valor-centinela');
    });

    expect(committedNames())->toBe(['Original'])
        ->and(AuditData::events(FC_A))->toBe(['created'])
        ->and(DB::transactionLevel())->toBe(0)
        ->and(app(OrganizationContext::class)->hasContext())->toBeFalse();
    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context) => $message === OrganizationContext::ABORTED_CATEGORY && $context === [
            'event.category' => OrganizationContext::ABORTED_CATEGORY, 'organization_id' => FC_A, 'sqlstate' => '25P02',
        ]
    );
});

it('#95 · un error capturado dentro de una transacción anidada (punto de guardado revertido) no lanza y lo demás se guarda', function () {
    $result = inOrganization(FC_A, function (): string {
        AuditItem::query()->create(['name' => 'Antes']);

        try {
            DB::transaction(function (): void {
                AuditItem::query()->create(['name' => 'Revertido']);
                DB::statement('select 1 / 0');
            });
        } catch (QueryException) {
            // el punto de guardado ya está revertido
        }

        AuditItem::query()->create(['name' => 'Después']);

        return 'guardado';
    });

    expect($result)->toBe('guardado')->and(committedNames())->toBe(['Original', 'Antes', 'Después']);
});

it('#95 · capturar el error DENTRO de la transacción anidada no revierte su punto de guardado: runFor() lanza', function () {
    expect(fn () => inOrganization(FC_A, function (): void {
        AuditItem::query()->create(['name' => 'Se perderá']);
        DB::transaction(fn () => swallowSqlError());
    }))->toThrow(TransactionAborted::class)
        ->and(committedNames())->toBe(['Original']);
});

it('#95 · runFor() anidado abortado: lanza, revierte solo lo suyo y la transacción exterior sigue sirviendo con su organización', function () {
    inOrganization(FC_A, function (): void {
        AuditItem::query()->create(['name' => 'Exterior antes']);

        expect(fn () => inOrganization(OrganizationData::ORG_B, function (): void {
            AuditItem::query()->create(['name' => 'Interior perdido']);
            swallowSqlError();
        }))->toThrow(TransactionAborted::class);

        expect(app(OrganizationContext::class)->organizationId())->toBe(FC_A)
            ->and(currentOrganizationSetting())->toBe((string) FC_A);
        AuditItem::query()->create(['name' => 'Exterior después']);
    });

    expect(committedNames())->toBe(['Original', 'Exterior antes', 'Exterior después'])
        ->and(inOrganization(OrganizationData::ORG_B, fn () => DB::table('audit_probe_items')->count()))->toBe(0);
});

it('#95 · con la transacción exterior ya abortada, un runFor() interior no tapa el error y el exterior lanza', function () {
    $inner = null;
    $outer = function () use (&$inner): void {
        inOrganization(FC_A, function () use (&$inner): void {
            swallowSqlError();

            try {
                inOrganization(OrganizationData::ORG_B, fn () => null);
            } catch (Throwable $e) {
                $inner = $e;
            }
        });
    };

    expect($outer)->toThrow(TransactionAborted::class);
    expect($inner)->toBeInstanceOf(QueryException::class)->and((string) $inner->getCode())->toBe('25P02')
        ->and(DB::transactionLevel())->toBe(0);
});

/** Registra `POST api/_testing/audit-abort` con la organización A y la acción dada. */
function abortRoute(Closure $action): void
{
    app(TestingOrganizationState::class)->set(FC_A);
    Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class])->post('/audit-abort', $action);
}

it('#95 · REQ-CORE-087 · por HTTP, capturar un error SQL responde 500 y no se ha guardado nada', function () {
    abortRoute(function () {
        AuditItem::query()->create(['name' => 'Se perderá']);
        swallowSqlError();

        return response()->json(['data' => 'guardado'], 201);
    });

    $this->postJson('/api/_testing/audit-abort')->assertInternalServerError();

    expect(committedNames())->toBe(['Original'])->and(AuditData::events(FC_A))->toBe(['created']);
});

it('#95 · por HTTP, si el controlador lanza un error SQL, el original queda en el registro antes que la transacción abortada', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event;
    });
    abortRoute(function () {
        AuditItem::query()->create(['name' => 'Se perderá']);
        DB::statement('select 1 / 0');
    });

    $this->postJson('/api/_testing/audit-abort')->assertInternalServerError();

    $categories = array_map(fn (MessageLogged $e) => $e->context['event.category'] ?? $e->context['exception']::class, $logged);
    expect($categories)->toBe([SanitizedExceptionReporter::CATEGORY, OrganizationContext::ABORTED_CATEGORY, TransactionAborted::class])
        ->and($logged[0]->context['exception'])->toContain('22012')
        ->and(committedNames())->toBe(['Original']);
});
