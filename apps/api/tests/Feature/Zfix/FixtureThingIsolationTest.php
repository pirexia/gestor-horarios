<?php

use App\Support\Http\PublicIdResolver;
use App\Support\Http\ResourceNotFound;
use App\Support\Organization\OrganizationContextMissing;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Modules\Zfix\Domain\Models\FixtureThing;
use Tests\Support\AuditData;
use Tests\Support\OrganizationData;

// Módulo ZFIX · REQ-CORE-906 · INV-001 · INV-003 · tabla zfix_things. Aislamiento entre organizaciones y auditoría de
// la entidad `FixtureThing`, con PostgreSQL real como horarios_app (RLS) y datos sintéticos de «Organización Ficticia A» y
// «Organización Ficticia B». Generado por `make:module` (stubs v2, spec 0.10). Cuando el módulo tenga endpoints,
// su especificación amplía el test a listado, detalle, edición, exportación y acciones masivas.

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    $this->own = inOrganization(OrganizationData::ORG_A, fn () => FixtureThing::query()->create([]));
    $this->foreign = inOrganization(OrganizationData::ORG_B, fn () => FixtureThing::query()->create([]));
});

it('REQ-CORE-906 · INV-001 · en el contexto de A el modelo no devuelve ni cuenta filas de B (zfix_things)', function () {
    $listed = inOrganization(OrganizationData::ORG_A, fn () => FixtureThing::query()->pluck('public_id')->all());
    $counted = inOrganization(OrganizationData::ORG_A, fn () => FixtureThing::query()->count());
    $foreignVisible = inOrganization(OrganizationData::ORG_A, fn () => FixtureThing::query()->where('public_id', $this->foreign->public_id)->exists());

    expect($listed)->toBe([$this->own->public_id])
        ->and($counted)->toBe(1)
        ->and($foreignVisible)->toBeFalse();
});

// Límite: este caso solo es efectivo cuando el módulo concede `UPDATE` sobre la tabla; con los privilegios por defecto
// (`SELECT` e `INSERT`) la base de datos rechaza el `UPDATE` por falta de privilegio y el caso pasa sin probar la RLS. La RLS la
// demuestran los demás casos (lectura, recuento, resolución del `public_id` y auditoría por organización).
it('REQ-CORE-906 · INV-001 · desde A no se modifica una fila de B (zfix_things)', function () {
    $updatedAt = fn () => inOrganization(OrganizationData::ORG_B, fn () => DB::table('zfix_things')->where('public_id', $this->foreign->public_id)->value('updated_at'));
    $before = $updatedAt();

    try {
        inOrganization(OrganizationData::ORG_A, fn () => FixtureThing::query()->where('public_id', $this->foreign->public_id)->update(['updated_at' => now()->addDay()]));
    } catch (Throwable) {
        // Rechazada por la base de datos o por la guarda de auditoría: lo que importa es que la fila de B no cambia.
    }

    expect($updatedAt())->toBe($before);
});

it('REQ-CORE-906 · INV-001 · sin contexto de organización el modelo falla en cerrado y la RLS devuelve cero filas (zfix_things)', function () {
    expect(fn () => FixtureThing::query()->count())->toThrow(OrganizationContextMissing::class);
    expect(DB::table('zfix_things')->count())->toBe(0);
});

it('REQ-CORE-906 · INV-001 · el public_id de B pedido desde A es «no encontrado» con PublicIdResolver (zfix_things)', function () {
    $resolve = fn (string $publicId) => inOrganization(OrganizationData::ORG_A, fn () => app(PublicIdResolver::class)->resolve(FixtureThing::class, $publicId));

    expect($resolve($this->own->public_id)->public_id)->toBe($this->own->public_id)
        ->and(fn () => $resolve($this->foreign->public_id))->toThrow(ResourceNotFound::class);
});

it('REQ-CORE-906 · INV-003 · crear una fila en A deja su fila created en el audit_logs de A y no en el de B (zfix_things)', function () {
    $rowsA = AuditData::rows(OrganizationData::ORG_A, 'zfix_thing');
    $rowsB = AuditData::rows(OrganizationData::ORG_B, 'zfix_thing');

    expect(array_column($rowsA, 'event'))->toBe(['created'])
        ->and($rowsA[0]['auditable_id'])->toBe($this->own->getKey())
        ->and(array_column($rowsB, 'event'))->toBe(['created'])
        ->and($rowsB[0]['auditable_id'])->toBe($this->foreign->getKey());
});
