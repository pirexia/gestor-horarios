<?php

use App\Http\Middleware\ResolveOrganization;
use App\Support\Audit\AuditRecorder;
use App\Support\Audit\AuditUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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

it('REQ-CORE-087 · capturar la excepción dentro de la transacción no confirma el cambio', function () {
    $this->travelTo('2030-06-01 10:00:00+00');

    inOrganization(FC_A, function (): void {
        try {
            $this->item->update(['name' => 'Cambiado sin rastro']);
        } catch (QueryException) {
            // quien captura no consigue confirmar: la transacción de PostgreSQL está abortada
        }
    });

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

/*
 * H-03 del ADR-004 · CARACTERIZACIÓN, no contrato: documenta lo que HOY ocurre si el código captura una excepción SQL
 * dentro de `runFor()` y sigue. PostgreSQL deja la transacción abortada, el COMMIT se convierte en ROLLBACK sin que PDO
 * avise y `runFor()` devuelve el resultado como si hubiera guardado. Si se corrige `runFor()`, estos dos tests deben
 * cambiar.
 */
it('H-03 · REQ-CORE-087 · tras capturar un error SQL dentro de runFor(), runFor() responde bien y no se ha guardado nada', function () {
    $result = inOrganization(FC_A, function (): string {
        AuditItem::query()->create(['name' => 'Se perderá']);

        try {
            DB::statement('select 1 / 0');
        } catch (QueryException) {
            // capturada y descartada
        }

        return 'guardado';
    });

    expect($result)->toBe('guardado')
        ->and(committedNames())->toBe(['Original'])
        ->and(AuditData::events(FC_A))->toBe(['created'])
        ->and(DB::transactionLevel())->toBe(0);
});

it('H-03 · REQ-CORE-087 · por HTTP la petición responde 201 y no se ha guardado nada', function () {
    app(TestingOrganizationState::class)->set(FC_A);
    Route::prefix('api/_testing')->middleware(['api', ResolveOrganization::class])->post('/audit-swallow', function () {
        AuditItem::query()->create(['name' => 'Se perderá']);

        try {
            DB::statement('select 1 / 0');
        } catch (QueryException) {
            // capturada y descartada
        }

        return response()->json(['data' => 'guardado'], 201);
    });

    $this->postJson('/api/_testing/audit-swallow')->assertCreated()->assertExactJson(['data' => 'guardado']);

    expect(committedNames())->toBe(['Original'])->and(AuditData::events(FC_A))->toBe(['created']);
});
