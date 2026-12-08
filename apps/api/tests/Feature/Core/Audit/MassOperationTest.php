<?php

use App\Support\Audit\UnauditedWrite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\ProbeParent;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Tests\Fixtures\Modules\Auditoria\Models\AuditLine;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.9 · INV-003 · Sin vías silenciosas, en EJECUCIÓN (INV-015). REQ-CORE-088; spec 0.9 DEC-99 y 103; ADR-004 §3.3 y
// §5. La prohibición textual está en ArchitectureTest (T-17). Tabla de fixtures: audit_probe_items.

const MO_A = OrganizationData::ORG_A;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    $this->item = inOrganization(MO_A, fn () => AuditItem::query()->create(['name' => 'Intacto', 'quantity' => 1]));
});

/** Estado de la tabla y del rastro, para demostrar que no se escribió nada. */
function auditSnapshot(): array
{
    return inOrganization(MO_A, fn () => [
        'items' => json_encode(DB::table('audit_probe_items')->orderBy('id')->get()),
        'audit' => DB::table('audit_logs')->count(),
    ]);
}

function expectUnaudited(Closure $operation): void
{
    $before = auditSnapshot();

    expect(fn () => inOrganization(MO_A, $operation))->toThrow(UnauditedWrite::class)
        ->and(auditSnapshot())->toBe($before);
}

$row = fn (): array => ['public_id' => strtolower((string) Str::ulid()), 'name' => 'Intruso'];

it('REQ-CORE-088 · una sentencia masiva sobre un auditable lanza y no cambia ninguna fila', function (Closure $operation) {
    expectUnaudited($operation);
})->with([
    'update' => [fn () => AuditItem::query()->update(['name' => 'x'])],
    'update con where por clave' => [fn () => AuditItem::query()->where('id', '>', 0)->update(['name' => 'x'])],
    'delete' => [fn () => AuditItem::query()->delete()],
    'delete sin borrado lógico' => [fn () => AuditLine::query()->delete()],
    'forceDelete' => [fn () => AuditItem::query()->forceDelete()],
    'increment' => [fn () => AuditItem::query()->increment('quantity')],
    'decrement' => [fn () => AuditItem::query()->decrement('quantity')],
    'incrementEach' => [fn () => AuditItem::query()->incrementEach(['quantity' => 1])],
    'decrementEach' => [fn () => AuditItem::query()->decrementEach(['quantity' => 1])],
    'touch con columna' => [fn () => AuditItem::query()->touch('deleted_at')],
    'restore masivo' => [fn () => AuditItem::query()->restore()],
    'insert' => [fn () => AuditItem::query()->insert($row())],
    'insert de varias filas' => [fn () => AuditItem::insert([$row(), $row()])],
    'insertGetId' => [fn () => AuditItem::query()->insertGetId($row())],
    'insertOrIgnore' => [fn () => AuditItem::query()->insertOrIgnore($row())],
    'insertOrIgnoreReturning' => [fn () => AuditItem::query()->insertOrIgnoreReturning($row())],
    'insertUsing' => [fn () => AuditItem::query()->insertUsing(['name'], DB::table('audit_probe_items')->select('name'))],
    'insertOrIgnoreUsing' => [fn () => AuditItem::query()->insertOrIgnoreUsing(['name'], DB::table('audit_probe_items')->select('name'))],
    'fillAndInsert' => [fn () => AuditItem::query()->fillAndInsert([['name' => 'x']])],
    'upsert' => [fn () => AuditItem::query()->upsert([$row()], ['id'])],
    'updateOrInsert' => [fn () => AuditItem::query()->updateOrInsert(['name' => 'Intacto'], ['name' => 'x'])],
    'updateFrom' => [fn () => AuditItem::query()->updateFrom(['name' => 'x'])],
    'truncate' => [fn () => AuditItem::query()->truncate()],
    'por una relación' => [fn () => AuditItem::query()->first()->lines()->update(['label' => 'x'])],
    'upsert por una relación' => [fn () => AuditItem::query()->first()->lines()->upsert([['label' => 'x']], ['id'])],
]);

it('REQ-CORE-088 · una operación de instancia silenciosa o con los eventos desactivados lanza y no escribe', function (Closure $operation) {
    expectUnaudited(fn () => $operation($this->item));
})->with([
    'saveQuietly' => [fn (AuditItem $i) => $i->forceFill(['name' => 'x'])->saveQuietly()],
    'saveQuietly de alta' => [fn () => (new AuditItem(['name' => 'x']))->saveQuietly()],
    'createQuietly' => [fn () => AuditItem::createQuietly(['name' => 'x'])],
    'updateQuietly' => [fn (AuditItem $i) => $i->updateQuietly(['name' => 'x'])],
    'deleteQuietly' => [fn (AuditItem $i) => $i->deleteQuietly()],
    'forceDeleteQuietly' => [fn (AuditItem $i) => $i->forceDeleteQuietly()],
    'incrementQuietly' => [fn (AuditItem $i) => $i->incrementQuietly('quantity')],
    'incrementEach de instancia en silencio' => [fn (AuditItem $i) => $i->incrementEachQuietly(['quantity' => 1])],
    'withoutEvents' => [fn (AuditItem $i) => Model::withoutEvents(fn () => $i->update(['name' => 'x']))],
    'saveOrIgnore' => [fn () => (new AuditItem(['name' => 'x']))->saveOrIgnore()],
]);

it('REQ-CORE-088 · restoreQuietly lanza y la fila sigue borrada', function () {
    inOrganization(MO_A, fn () => $this->item->delete());

    expectUnaudited(fn () => $this->item->restoreQuietly());
});

it('REQ-CORE-088 · con Event::fake() o sin despachador de eventos las escrituras auditables fallan', function () {
    $dispatcher = Model::getEventDispatcher();

    Event::fake();
    try {
        expectUnaudited(fn () => $this->item->update(['name' => 'x']));
    } finally {
        Model::setEventDispatcher($dispatcher);
    }

    Model::unsetEventDispatcher();
    try {
        expectUnaudited(fn () => AuditItem::query()->create(['name' => 'x']));
    } finally {
        Model::setEventDispatcher($dispatcher);
    }
});

it('REQ-CORE-088 · el testigo no sobrevive a una operación cancelada por otro oyente (ADR-004 §3.6)', function () {
    $cancel = true;
    AuditItem::updating(function () use (&$cancel) {
        return $cancel ? false : null;
    });
    AuditItem::deleting(function () use (&$cancel) {
        return $cancel ? false : null;
    });

    expect(inOrganization(MO_A, fn () => $this->item->update(['name' => 'x'])))->toBeFalse()
        ->and(inOrganization(MO_A, fn () => $this->item->delete()))->toBeFalse();

    expectUnaudited(fn () => $this->item->saveQuietly());
    expectUnaudited(fn () => $this->item->deleteQuietly());
});

it('REQ-CORE-088 · el testigo de una restauración cancelada solo sirve para restaurar', function () {
    AuditItem::restoring(fn () => false);
    expect(inOrganization(MO_A, fn () => $this->item->restore()))->toBeFalse();

    expectUnaudited(fn () => $this->item->updateQuietly(['name' => 'x']));
});

it('REQ-CORE-088 · una consulta más amplia lanzada con el testigo armado no lo consume', function () {
    $attempt = null;
    AuditItem::updating(function (AuditItem $model) use (&$attempt): void {
        try {
            $model->newModelQuery()->update(['name' => 'masivo']);
        } catch (UnauditedWrite $e) {
            $attempt = $e;
        }
    });

    inOrganization(MO_A, fn () => $this->item->update(['name' => 'legítimo']));

    expect($attempt)->toBeInstanceOf(UnauditedWrite::class)
        ->and(AuditData::events(MO_A))->toBe(['created', 'updated'])
        ->and(inOrganization(MO_A, fn () => AuditItem::query()->pluck('name')->all()))->toBe(['legítimo']);
});

it('REQ-CORE-088 · el touch masivo (solo updated_at) está permitido y no deja fila', function () {
    $this->travel(1)->minutes();

    expect(inOrganization(MO_A, fn () => AuditItem::query()->touch()))->toBe(1)
        ->and(inOrganization(MO_A, fn () => AuditItem::query()->update(['updated_at' => now()])))->toBe(1)
        ->and(AuditData::events(MO_A))->toBe(['created']);
});

it('REQ-CORE-088 · las mismas operaciones sobre las sondas no auditables del 0.7 siguen funcionando (DEC-103)', function () {
    ProbeData::seed();

    inOrganization(ProbeData::ORG_A, function () {
        expect(ProbeParent::query()->update(['visits' => 1]))->toBe(3)
            ->and(ProbeParent::query()->increment('visits'))->toBe(3)
            ->and(ProbeParent::query()->touch('deleted_at'))->toBe(3)
            ->and(ProbeParent::query()->where('code', 'P-1')->insert([
                'public_id' => ProbeData::parentPublicId(ProbeData::ORG_A, 9), 'code' => 'P-9', 'secret_note' => 'x',
            ]))->toBeTrue()
            ->and(ProbeParent::query()->where('code', 'P-9')->delete())->toBe(1);
    });

    expect(AuditData::events(MO_A))->toBe(['created']);
});
