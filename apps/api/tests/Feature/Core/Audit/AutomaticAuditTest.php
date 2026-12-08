<?php

use App\Support\Audit\AuditRegistry;
use App\Support\Audit\InvalidAuditData;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Fixtures\Modules\Auditoria\Models\AuditLine;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Paso 0.9 · INV-003 · Auditoría automática de escrituras por instancia (INV-015). REQ-CORE-085 y 086; spec 0.9 §5.1 y
// DEC-96; ADR-004 §3 (un caso por fila de §3.4). Tablas de fixtures: audit_probe_items y audit_probe_lines.

const AA_A = OrganizationData::ORG_A;
const AA_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
});

/** @param  array<string, mixed>  $attributes */
function auditItem(array $attributes = [], int $organizationId = AA_A): AuditItem
{
    return inOrganization($organizationId, fn () => AuditItem::query()->create($attributes + ['name' => 'Elemento Ficticio']));
}

it('REQ-CORE-085 · REQ-CORE-086 · INV-003 · el alta deja una fila created con el alias, el ID interno, lo escrito y actor sistema', function () {
    $item = auditItem(['note' => 'nota sintética', 'quantity' => 2]);

    $rows = AuditData::rows(AA_A);

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray([
        'organization_id' => AA_A, 'event' => 'created', 'auditable_type' => 'fixture_item', 'auditable_id' => $item->getKey(),
        'actor_type' => 'sistema', 'actor_user_id' => null,
        'changes' => ['name' => ['after' => 'Elemento Ficticio'], 'note' => ['changed' => true], 'quantity' => ['after' => 2]],
        'context' => ['origin' => 'console'],
    ]);
    expect($rows[0]['request_id'])->toMatch('/^[0-7][0-9a-hjkmnp-tv-z]{25}$/');
});

it('REQ-CORE-085 · occurred_at sale del reloj de la aplicación, en UTC (INV-011)', function () {
    $this->travelTo(new DateTimeImmutable('2027-01-01 00:30:00', new DateTimeZone('Europe/Madrid')));   // aún 2026 en UTC

    auditItem();

    expect(inOrganization(AA_A, fn () => DB::table('audit_logs_2026')->count()))->toBe(1)
        ->and(inOrganization(AA_A, fn () => DB::selectOne("select to_char(occurred_at at time zone 'UTC', 'YYYY-MM-DD HH24:MI') as at from audit_logs")->at))->toBe('2026-12-31 23:30');
});

it('REQ-CORE-085 · la modificación deja antes y después, también el de una columna que seguía con su valor por defecto', function () {
    $item = auditItem();

    inOrganization(AA_A, fn () => $item->update(['name' => 'Otro Nombre Ficticio', 'status' => 'listo']));

    expect(AuditData::events(AA_A))->toBe(['created', 'updated'])
        ->and(AuditData::last(AA_A)['changes'])->toEqual([
            'name' => ['before' => 'Elemento Ficticio', 'after' => 'Otro Nombre Ficticio'],
            'status' => ['before' => 'draft', 'after' => 'listo'],
        ]);
});

it('REQ-CORE-085 · un modelo leído con columnas parciales registra el valor anterior real, no un nulo', function () {
    $id = auditItem(['quantity' => 7])->getKey();

    inOrganization(AA_A, function () use ($id) {
        $partial = AuditItem::query()->select(['id', 'organization_id'])->findOrFail($id);
        $partial->quantity = 8;
        $partial->save();
    });

    expect(AuditData::last(AA_A)['changes'])->toEqual(['quantity' => ['before' => 7, 'after' => 8]]);
});

it('REQ-CORE-085 · un touch o un guardado sin cambios no deja fila (DEC-96)', function () {
    $item = auditItem();
    $this->travel(1)->minutes();

    inOrganization(AA_A, function () use ($item) {
        $item->touch();
        $item->save();
    });

    expect(AuditData::events(AA_A))->toBe(['created']);
});

it('REQ-CORE-085 · increment() y decrement() de instancia dejan una fila updated con antes y después', function () {
    $item = auditItem(['quantity' => 5]);

    inOrganization(AA_A, function () use ($item) {
        $item->increment('quantity', 3);
        $item->decrement('quantity');
    });

    $rows = AuditData::rows(AA_A);
    expect(AuditData::events(AA_A))->toBe(['created', 'updated', 'updated'])
        ->and($rows[1]['changes'])->toEqual(['quantity' => ['before' => 5, 'after' => 8]])
        ->and($rows[2]['changes'])->toEqual(['quantity' => ['before' => 8, 'after' => 7]]);
});

it('REQ-CORE-085 · el borrado lógico deja deleted solo con deleted_at y la restauración UNA fila restored', function () {
    $item = auditItem();

    inOrganization(AA_A, fn () => $item->delete());
    $deleted = AuditData::last(AA_A);

    inOrganization(AA_A, fn () => $item->restore());
    $restored = AuditData::last(AA_A);

    expect(AuditData::events(AA_A))->toBe(['created', 'deleted', 'restored'])
        ->and(array_keys($deleted['changes']))->toBe(['deleted_at'])
        ->and($deleted['changes']['deleted_at']['before'])->toBeNull()
        ->and($deleted['changes']['deleted_at']['after'])->not->toBeNull()
        ->and(array_keys($restored['changes']))->toBe(['deleted_at'])
        ->and($restored['changes']['deleted_at']['before'])->not->toBeNull()
        ->and($restored['changes']['deleted_at']['after'])->toBeNull();
});

it('REQ-CORE-085 · restaurar con otras columnas modificadas en memoria las incluye en la fila restored (ADR-004 §3.5)', function () {
    $item = auditItem();

    inOrganization(AA_A, function () use ($item) {
        $item->delete();
        $item->name = 'Nombre al restaurar';
        $item->restore();
    });

    expect(AuditData::events(AA_A))->toBe(['created', 'deleted', 'restored'])
        ->and(AuditData::last(AA_A)['changes']['name'])->toEqual(['before' => 'Elemento Ficticio', 'after' => 'Nombre al restaurar']);
});

it('REQ-CORE-085 · restaurar lo que no está borrado no deja fila, y el cambio siguiente es updated', function () {
    $item = auditItem();

    inOrganization(AA_A, function () use ($item) {
        $item->restore();
        $item->update(['name' => 'Después']);
    });

    expect(AuditData::events(AA_A))->toBe(['created', 'updated']);
});

it('REQ-CORE-085 · el borrado físico (sin borrado lógico) deja deleted con el valor anterior de las columnas con valor', function () {
    $item = auditItem();
    $line = inOrganization(AA_A, fn () => $item->lines()->create(['label' => 'línea ficticia', 'note' => 'privada']));

    inOrganization(AA_A, fn () => $line->delete());

    expect(AuditData::events(AA_A, 'fixture_line'))->toBe(['created', 'deleted'])
        ->and(AuditData::last(AA_A)['changes'])->toEqual([
            'item_id' => ['before' => $item->getKey()],
            'label' => ['before' => 'línea ficticia'],
        ]);
});

it('REQ-CORE-085 · forceDelete() de un modelo con borrado lógico deja deleted con los valores anteriores', function () {
    $item = auditItem(['quantity' => 4, 'api_token' => 'tok-sintetico-1']);

    inOrganization(AA_A, fn () => $item->forceDelete());

    $changes = AuditData::last(AA_A)['changes'];
    expect(AuditData::events(AA_A))->toBe(['created', 'deleted'])
        ->and(array_keys($changes))->toBe(['deleted_at', 'name', 'quantity', 'status'])
        ->and($changes['name'])->toBe(['before' => 'Elemento Ficticio'])
        ->and($changes['status'])->toBe(['before' => 'draft']);
});

it('REQ-CORE-086 · INV-003 · de lo oculto y de lo que parece un secreto solo consta que cambió: ningún valor llega a la fila', function () {
    $item = auditItem(['note' => 'nota-centinela-1', 'api_token' => 'token-centinela-1']);

    inOrganization(AA_A, fn () => $item->update(['name' => 'Visible', 'note' => 'nota-centinela-2', 'api_token' => 'token-centinela-2']));

    $raw = inOrganization(AA_A, fn () => json_encode(DB::table('audit_logs')->get()));
    expect(AuditData::last(AA_A)['changes'])->toEqual([
        'name' => ['before' => 'Elemento Ficticio', 'after' => 'Visible'],
        'note' => ['changed' => true],
        'api_token' => ['changed' => true],
    ]);
    expect($raw)->not->toContain('centinela');
});

it('REQ-CORE-086 · una modificación solo de columnas ocultas deja su fila', function () {
    $item = auditItem();

    inOrganization(AA_A, fn () => $item->update(['note' => 'algo']));

    expect(AuditData::last(AA_A)['changes'])->toEqual(['note' => ['changed' => true]]);
});

it('REQ-CORE-085 · $touches sigue funcionando sobre un auditable y no deja fila del elemento', function () {
    $item = auditItem();
    $before = inOrganization(AA_A, fn () => $item->fresh()->updated_at);
    $this->travel(2)->minutes();

    inOrganization(AA_A, fn () => AuditLine::query()->create(['item_id' => $item->getKey(), 'label' => 'toca']));

    expect(inOrganization(AA_A, fn () => $item->fresh()->updated_at)->greaterThan($before))->toBeTrue()
        ->and(AuditData::events(AA_A, 'fixture_item'))->toBe(['created'])
        ->and(AuditData::events(AA_A, 'fixture_line'))->toBe(['created']);
});

it('REQ-CORE-085 · una operación que otro oyente cancela no escribe nada ni deja fila', function () {
    $item = auditItem();
    AuditItem::updating(fn () => false);

    expect(inOrganization(AA_A, fn () => $item->update(['name' => 'Cancelado'])))->toBeFalse()
        ->and(AuditData::events(AA_A))->toBe(['created']);
});

it('REQ-CORE-085 · un oyente que guarda la misma instancia dentro del borrado deja las dos filas', function () {
    $item = auditItem();
    AuditItem::deleting(function (AuditItem $model): void {
        $model->status = 'cerrado';
        $model->save();
    });

    inOrganization(AA_A, fn () => $item->delete());

    expect(AuditData::events(AA_A))->toBe(['created', 'updated', 'deleted']);
});

it('REQ-CORE-085 · si la sentencia no afecta a ninguna fila no se registra un cambio que no ocurrió', function () {
    $line = inOrganization(AA_A, fn () => AuditLine::query()->create(['item_id' => auditItem()->getKey(), 'label' => 'x']));

    inOrganization(AA_A, function () use ($line) {
        DB::table('audit_probe_lines')->where('id', $line->getKey())->delete();
        $line->update(['label' => 'y']);
        $line->delete();
    });

    expect(AuditData::events(AA_A, 'fixture_line'))->toBe(['created']);
});

it('REQ-CORE-085 · INV-001 · la fila es de la organización del contexto vigente: B no ve las de A, tampoco anidando contextos', function () {
    auditItem();

    expect(AuditData::rows(AA_B))->toBe([]);

    inOrganization(AA_A, fn () => auditItem(['name' => 'En B'], AA_B));

    expect(AuditData::rows(AA_A))->toHaveCount(1)->and(AuditData::rows(AA_B))->toHaveCount(1)
        ->and(AuditData::last(AA_B)['organization_id'])->toBe(AA_B);
});

it('REQ-CORE-085 · en una organización archivada no se escribe ni el cambio ni su fila', function () {
    OrganizationData::setStatus(AA_A, 'archivada');

    expect(fn () => auditItem())->toThrow(QueryException::class)
        ->and(AuditData::rows(AA_A))->toBe([]);
});

it('REQ-CORE-086 · un modelo auditable sin alias registrado falla antes de escribir', function () {
    $this->app->instance(AuditRegistry::class, new AuditRegistry(config('audit')));

    expect(fn () => auditItem())->toThrow(InvalidAuditData::class)
        ->and(inOrganization(AA_A, fn () => DB::table('audit_probe_items')->count()))->toBe(0);
});
