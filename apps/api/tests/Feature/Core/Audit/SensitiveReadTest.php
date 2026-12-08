<?php

use App\Support\Audit\AuditExecution;
use App\Support\Audit\AuditRecorder;
use App\Support\Audit\InvalidAuditData;
use App\Support\Audit\SensitiveReadDenied;
use App\Support\Audit\UnrecordedSensitiveRead;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Fixtures\Http\TestingAuditActorState;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Fixtures\Modules\Auditoria\Infrastructure\AuditoriaAudit;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Fixtures\Modules\Auditoria\Models\AuditLine;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · INV-003 · INV-008 · Lectura auditada de datos sensibles, con cupo (INV-015). REQ-CORE-091; spec 0.9 §5.4,
// DEC-97, 100, 114 y 121; ADR-004 §8. Tabla de fixtures: audit_probe_items. Fallo en cerrado con transacciones reales:
// CoreCommitted/Audit/SensitiveReadCommittedTest. Valores sintéticos.

const SR_A = OrganizationData::ORG_A;

const SR_B = OrganizationData::ORG_B;

const SR_SENTINEL = 'CENTINELA-SINTETICO-SENSIBLE';

const SR_USER = 4242;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    app(TestingOrganizationState::class)->set(SR_A);
    app(TestingAuditActorState::class)->set(SR_USER);
    $this->item = inOrganization(SR_A, fn () => AuditItem::query()->create(['name' => 'De A', 'sensitive_note' => SR_SENTINEL]));
});

function sensitiveUrl(AuditItem $item, string $suffix = '/sensitive'): string
{
    return "/api/_testing/audit/items/{$item->public_id}{$suffix}";
}

/** @return list<array<string, mixed>> */
function readRows(int $organizationId = SR_A): array
{
    return array_values(array_filter(AuditData::rows($organizationId), fn (array $row) => $row['event'] === 'read'));
}

it('REQ-CORE-091 · INV-003 · la lectura deja una fila read sin changes, con alias, ID interno, finalidad y actor, y la respuesta lleva el dato', function () {
    $response = $this->getJson(sensitiveUrl($this->item))->assertOk()->assertJsonPath('data.sensitive_note', SR_SENTINEL);

    expect(readRows())->toHaveCount(1)
        ->and(readRows()[0])->toMatchArray([
            'auditable_type' => 'fixture_item',
            'auditable_id' => $this->item->getKey(),
            'actor_type' => 'usuario',
            'actor_user_id' => SR_USER,
            'changes' => null,
            'context' => ['origin' => 'http', 'purpose' => AuditoriaAudit::PURPOSE],
            'request_id' => $response->headers->get('X-Request-Id'),
        ])
        ->and(json_encode(AuditData::rows(SR_A)))->not->toContain(SR_SENTINEL);   // INV-008: ni la fila del alta
});

it('REQ-CORE-091 · la serialización ordinaria del modelo no lleva el atributo, ni forzando su visibilidad', function () {
    $this->getJson(sensitiveUrl($this->item, ''))->assertOk()->assertJsonPath('data.name', 'De A')
        ->assertJsonMissingPath('data.sensitive_note');

    inOrganization(SR_A, function (): void {
        $item = AuditItem::query()->findOrFail($this->item->getKey());
        $line = AuditLine::query()->create(['item_id' => $item->getKey(), 'label' => 'L']);

        foreach ([
            json_encode($item),
            json_encode($item->makeVisible('sensitive_note')),
            json_encode($item->setHidden([])),
            json_encode($item->setVisible(['sensitive_note', 'name'])),
            json_encode($line->load('item')),
            json_encode(AuditItem::query()->get()),
        ] as $json) {
            expect($json)->not->toContain(SR_SENTINEL);
        }
    });
});

it('REQ-CORE-091 · devolver el atributo sin recordRead falla con un error tipado y no lo envía', function () {
    $this->withoutExceptionHandling();
    expect(fn () => $this->getJson(sensitiveUrl($this->item, '/unrecorded')))->toThrow(UnrecordedSensitiveRead::class);

    $this->withExceptionHandling();
    $response = $this->getJson(sensitiveUrl($this->item, '/unrecorded'))->assertInternalServerError();

    expect($response->getContent())->not->toContain(SR_SENTINEL)->and(readRows())->toBe([]);
});

it('REQ-CORE-091 · ninguna forma de leer el atributo desde el modelo funciona sin su fila read', function (Closure $read) {
    inOrganization(SR_A, function () use ($read): void {
        $item = AuditItem::query()->findOrFail($this->item->getKey());

        expect(fn () => $read($item))->toThrow(UnrecordedSensitiveRead::class);
    });
})->with([
    'propiedad' => [fn (AuditItem $item) => $item->sensitive_note],
    'getAttribute' => [fn (AuditItem $item) => $item->getAttribute('sensitive_note')],
    'only' => [fn (AuditItem $item) => $item->only(['name', 'sensitive_note'])],
    'getOriginal de la columna' => [fn (AuditItem $item) => $item->getOriginal('sensitive_note')],
    'value del constructor' => [fn (AuditItem $item) => AuditItem::query()->whereKey($item->getKey())->value('sensitive_note')],
]);

it('REQ-CORE-091 · getOriginal() completo omite el atributo y escribirlo no exige lectura', function () {
    inOrganization(SR_A, function (): void {
        $item = AuditItem::query()->findOrFail($this->item->getKey());

        expect($item->getOriginal())->toHaveKey('name')->not->toHaveKey('sensitive_note')
            ->and($item->update(['sensitive_note' => 'OTRO-SINTETICO']))->toBeTrue();
    });

    expect(AuditData::last(SR_A))->toMatchArray(['event' => 'updated', 'changes' => ['sensitive_note' => ['changed' => true]]]);
});

it('REQ-CORE-091 · el testigo es del objeto leído y de la petición o el trabajo que lo registró', function () {
    $other = inOrganization(SR_A, fn () => AuditItem::query()->create(['name' => 'Otro', 'sensitive_note' => 'OTRO-SINTETICO']));

    inOrganization(SR_A, function () use ($other): void {
        app(AuditExecution::class)->runJob(SR_USER, null, function () use ($other): void {
            app(AuditRecorder::class)->recordRead($this->item, AuditoriaAudit::PURPOSE);

            expect($this->item->sensitive_note)->toBe(SR_SENTINEL)
                ->and($this->item->getOriginal('sensitive_note'))->toBe(SR_SENTINEL)
                ->and(fn () => $other->sensitive_note)->toThrow(UnrecordedSensitiveRead::class);
        });

        expect(fn () => $this->item->sensitive_note)->toThrow(UnrecordedSensitiveRead::class);
    });

    expect(readRows())->toHaveCount(1)
        ->and(readRows()[0])->toMatchArray(['actor_user_id' => SR_USER, 'context' => ['origin' => 'queue', 'purpose' => AuditoriaAudit::PURPOSE]]);
});

it('REQ-CORE-091 · si se revierte la transacción que escribió la fila read, el testigo deja de valer', function () {
    inOrganization(SR_A, function (): void {
        app(AuditExecution::class)->runJob(SR_USER, null, function (): void {
            try {
                DB::transaction(function (): void {
                    app(AuditRecorder::class)->recordRead($this->item, AuditoriaAudit::PURPOSE);
                    throw new RuntimeException('revertir');
                });
            } catch (RuntimeException) {
                // el punto de guardado se lleva la fila
            }

            expect(fn () => $this->item->sensitive_note)->toThrow(UnrecordedSensitiveRead::class);
        });
    });

    expect(readRows())->toBe([]);
});

it('REQ-CORE-091 · DEC-121 · sin usuario se deniega: 403, sin dato, sin fila read y sin gastar cupo', function () {
    config()->set('audit.read_quota_per_minute', 1);
    app(TestingAuditActorState::class)->set(null);

    foreach ([1, 2] as $attempt) {
        $response = $this->getJson(sensitiveUrl($this->item))->assertForbidden()->assertJsonPath('message', '');
        expect($response->getContent())->not->toContain(SR_SENTINEL);
    }
    // Consola y trabajo sin actor estampado, igual.
    expect(fn () => inOrganization(SR_A, fn () => app(AuditRecorder::class)->recordRead($this->item, AuditoriaAudit::PURPOSE)))
        ->toThrow(SensitiveReadDenied::class)
        ->and(fn () => inOrganization(SR_A, fn () => app(AuditExecution::class)->runJob(null, null,
            fn () => app(AuditRecorder::class)->recordRead($this->item, AuditoriaAudit::PURPOSE))))
        ->toThrow(SensitiveReadDenied::class)
        ->and(readRows())->toBe([]);
});

it('REQ-CORE-091 · superado el cupo, 429 con Retry-After, sin dato ni fila read y con el evento, y los demás usuarios no se ven afectados', function () {
    config()->set('audit.read_quota_per_minute', 3);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = [$event->message, $event->context];
    });
    $this->freezeTime();

    foreach ([1, 2, 3] as $read) {
        $this->getJson(sensitiveUrl($this->item))->assertOk();
    }
    $response = $this->getJson(sensitiveUrl($this->item))->assertTooManyRequests()->assertHeader('Retry-After', '60')
        ->assertJsonPath('message', '');

    expect($response->getContent())->not->toContain(SR_SENTINEL)
        ->and(readRows())->toHaveCount(3)
        ->and($logged)->toBe([['audit.read_quota_exceeded', [
            'event.category' => 'audit.read_quota_exceeded',
            'organization_id' => SR_A,
            'actor_user_id' => SR_USER,
            'resource' => 'fixture_item',
        ]]]);

    app(TestingAuditActorState::class)->set(SR_USER + 1);
    $this->getJson(sensitiveUrl($this->item))->assertOk();

    // El mismo usuario en otra organización tiene su propio cupo.
    app(TestingAuditActorState::class)->set(SR_USER);
    $itemB = inOrganization(SR_B, fn () => AuditItem::query()->create(['name' => 'De B', 'sensitive_note' => 'B-SINTETICO']));
    app(TestingOrganizationState::class)->set(SR_B);
    $this->getJson(sensitiveUrl($itemB))->assertOk();

    // Y al pasar la ventana, vuelve a poder.
    app(TestingOrganizationState::class)->set(SR_A);
    $this->travel(61)->seconds();
    $this->getJson(sensitiveUrl($this->item))->assertOk();
});

it('REQ-CORE-091 · DEC-114 · el cupo por defecto es 30 por minuto', function () {
    expect(config('audit.read_quota_per_minute'))->toBe(30);
    $this->freezeTime();

    for ($read = 1; $read <= 30; $read++) {
        $this->getJson(sensitiveUrl($this->item))->assertOk();
    }
    $this->getJson(sensitiveUrl($this->item))->assertTooManyRequests();

    expect(readRows())->toHaveCount(30);
});

it('REQ-CORE-091 · un cupo configurado por debajo de 1 equivale a 1', function (mixed $configured) {
    config()->set('audit.read_quota_per_minute', $configured);

    $this->getJson(sensitiveUrl($this->item))->assertOk();
    $this->getJson(sensitiveUrl($this->item))->assertTooManyRequests();
})->with(['cero' => [0], 'negativo' => [-5], 'texto' => ['abc']]);

it('REQ-CORE-091 · un «no encontrado» no consume cupo ni deja fila read', function () {
    config()->set('audit.read_quota_per_minute', 1);

    foreach ([1, 2, 3] as $attempt) {
        $this->getJson('/api/_testing/audit/items/01k00000000000000000000009/sensitive')->assertNotFound();
    }
    $this->getJson(sensitiveUrl($this->item))->assertOk();

    expect(readRows())->toHaveCount(1);
});

it('REQ-CORE-091 · DEC-97 · la finalidad es del registro cerrado y una lectura no se escribe como evento explícito', function () {
    inOrganization(SR_A, function (): void {
        app(AuditExecution::class)->runJob(SR_USER, null, function (): void {
            $recorder = app(AuditRecorder::class);

            expect(fn () => $recorder->recordRead($this->item, 'otra.finalidad'))->toThrow(InvalidAuditData::class)
                ->and(fn () => $recorder->recordRead($this->item, 'Diagnóstico de la persona'))->toThrow(InvalidAuditData::class)
                ->and(fn () => $recorder->record($this->item, 'read'))->toThrow(InvalidAuditData::class)
                ->and(fn () => $recorder->recordRead(new AuditItem, AuditoriaAudit::PURPOSE))->toThrow(InvalidAuditData::class);
        });
    });

    expect(readRows())->toBe([]);
});
