<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;
use Tests\Support\ProbeData;

// Paso 0.8 · Catálogo compartido `modules` y tabla `module_subscriptions` (INV-001, INV-002, INV-015). REQ-CORE-075 y
// 076. Spec §5.1 y §9.6; DEC-55, 70 y 76.
// La aplicación no escribe catálogos: las filas las crea horarios_owner en una transacción que se revierte.

const MS_A = OrganizationData::ORG_A;
const MS_B = OrganizationData::ORG_B;

/** @param  array<string, mixed>  $overrides */
function moduleRow(array $overrides = []): array
{
    return $overrides + ['code' => 'CORE', 'name_key' => 'modules.core', 'phase' => 0, 'essential' => true];
}

it('REQ-CORE-075 · admite los códigos del §6 y deja depends_on vacío por defecto', function (string $code) {
    ProbeData::ownerSandbox(function () use ($code) {
        expect(CoreData::state(fn () => DB::table('modules')->insert(moduleRow(['code' => $code])), 'pgsql_owner'))->toBe('ok');

        $row = DB::selectOne('select depends_on::text as depends_on, created_at, updated_at from modules where code = ?', [$code]);
        expect($row->depends_on)->toBe('{}')->and($row->created_at)->not->toBeNull()->and($row->updated_at)->not->toBeNull();
    });
})->with(['CORE', 'BO', 'ONCALL', 'ABCDEFGH']);

it('REQ-CORE-075 · rechaza un código que no sigue el formato del §6', function (string $code) {
    ProbeData::ownerSandbox(function () use ($code) {
        expect(CoreData::state(fn () => DB::table('modules')->insert(moduleRow(['code' => $code])), 'pgsql_owner'))->toBe('23514');
    });
})->with(['vacío' => [''], 'una letra' => ['A'], 'nueve letras' => ['ABCDEFGHI'], 'minúsculas' => ['core'], 'con cifra' => ['CORE1'], 'con guion' => ['ON-CALL'], 'con espacio' => ['CORE ']]);

it('REQ-CORE-075 · rechaza un código repetido', function () {
    ProbeData::ownerSandbox(function () {
        DB::table('modules')->insert(moduleRow());

        expect(CoreData::state(fn () => DB::table('modules')->insert(moduleRow()), 'pgsql_owner'))->toBe('23505');
    });
});

it('REQ-CORE-075 · horarios_app solo puede leer el catálogo', function (string $sql) {
    expect(DB::table('modules')->count())->toBeInt()
        ->and(CoreData::state(fn () => DB::statement($sql)))->toBe('42501');
})->with([
    'insert' => ["insert into modules (code, name_key, phase, essential) values ('CORE', 'modules.core', 0, true)"],
    'update' => ["update modules set name_key = 'x'"],
    'delete' => ['delete from modules'],
    'truncate' => ['truncate modules cascade'],
]);

it('REQ-CORE-075 · horarios_platform y horarios_resolver no leen el catálogo', function (string $connection) {
    expect(CoreData::state(fn () => DB::connection($connection)->select('select count(*) from modules'), $connection))->toBe('42501');
})->with(['pgsql_platform', 'pgsql_resolver']);

/** Alta de una suscripción como la hace la plataforma (DEC-76): `organization_id` explícito y sin `RETURNING`. */
function subscribe(int $organizationId, int $moduleId): string
{
    return CoreData::state(
        fn () => DB::connection('pgsql_platform')->table('module_subscriptions')->insert(['organization_id' => $organizationId, 'module_id' => $moduleId]),
        'pgsql_platform',
    );
}

describe('REQ-CORE-076', function () {
    beforeEach(function () {
        $this->beforeApplicationDestroyed(function () {
            OrganizationData::purge();
            CoreData::purgePermissions();
        });
        OrganizationData::createPair();
        $this->module = CoreData::module();
    });

    it('REQ-CORE-076 · la plataforma pone el módulo disponible, desactivado por defecto, y la organización lo activa y lo desactiva', function () {
        expect(subscribe(MS_A, $this->module))->toBe('ok');

        inOrganization(MS_A, function () {
            $row = DB::table('module_subscriptions')->sole();
            expect($row->enabled)->toBeFalse()->and($row->enabled_changed_at)->toBeNull()->and($row->created_at)->not->toBeNull();

            foreach ([true, false] as $enabled) {
                expect(DB::table('module_subscriptions')->update([
                    'enabled' => $enabled, 'enabled_changed_at' => '2026-12-08 10:00:00+00', 'updated_at' => '2026-12-08 10:00:00+00',
                ]))->toBe(1)
                    ->and(DB::table('module_subscriptions')->value('enabled'))->toBe($enabled);
            }
        });
    });

    it('REQ-CORE-076 · la aplicación no crea ni borra suscripciones ni cambia sus demás columnas', function () {
        subscribe(MS_A, $this->module);
        $other = CoreData::module('FICB');

        inOrganization(MS_A, function () use ($other) {
            expect(CoreData::state(fn () => DB::table('module_subscriptions')->insert(['module_id' => $other])))->toBe('42501')
                ->and(CoreData::state(fn () => DB::table('module_subscriptions')->delete()))->toBe('42501')
                ->and(CoreData::state(fn () => DB::statement('truncate module_subscriptions')))->toBe('42501');
            foreach (['id = id', 'organization_id = organization_id', "module_id = {$other}", 'created_at = created_at'] as $assignment) {
                expect(CoreData::state(fn () => DB::statement("update module_subscriptions set {$assignment}")))->toBe('42501', $assignment);
            }
        });

        DB::connection('pgsql_owner')->table('modules')->where('code', 'FICB')->delete();
    });

    it('REQ-CORE-076 · una suscripción no se repite en la organización, y otra organización puede tener el mismo módulo', function () {
        expect(subscribe(MS_A, $this->module))->toBe('ok')
            ->and(subscribe(MS_A, $this->module))->toBe('23505')
            ->and(subscribe(MS_B, $this->module))->toBe('ok');
    });

    it('REQ-CORE-076 · la suscripción de A no se ve ni se toca con el contexto B ni sin contexto', function () {
        subscribe(MS_A, $this->module);

        inOrganization(MS_B, function () {
            expect(DB::table('module_subscriptions')->count())->toBe(0)
                ->and(DB::table('module_subscriptions')->update(['enabled' => true]))->toBe(0);
        });
        expect(DB::table('module_subscriptions')->count())->toBe(0);

        inOrganization(MS_A, function () {
            expect(DB::table('module_subscriptions')->value('enabled'))->toBeFalse();
        });
    });

    it('REQ-CORE-076 · la plataforma solo inserta: no lee, no cambia, no borra ni usa RETURNING (DEC-76)', function (string $sql) {
        subscribe(MS_A, $this->module);

        expect(CoreData::state(fn () => DB::connection('pgsql_platform')->select($sql), 'pgsql_platform'))->toBe('42501');
    })->with([
        'select' => ['select count(*) from module_subscriptions'],
        'update' => ['update module_subscriptions set enabled = true'],
        'delete' => ['delete from module_subscriptions'],
        'returning' => ['insert into module_subscriptions (organization_id, module_id) select 202, 1 returning id'],
    ]);

    it('REQ-CORE-076 · REQ-CORE-074 · en una organización archivada ni se da de alta ni se activa (disparador)', function () {
        $other = CoreData::module('FICB');
        subscribe(MS_A, $this->module);
        OrganizationData::setStatus(MS_A, 'archivada');

        expect(subscribe(MS_A, $other))->toBe('55000');
        inOrganization(MS_A, function () {
            expect(CoreData::state(fn () => DB::table('module_subscriptions')->update(['enabled' => true])))->toBe('55000');
        });

        DB::connection('pgsql_owner')->table('modules')->where('code', 'FICB')->delete();
    });
});
