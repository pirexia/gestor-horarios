<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;

// Paso 0.8 · Tabla real `user_identities` (INV-001, INV-010, INV-015). REQ-AUTH-004 a 006, REQ-CORE-061 y 074.
// Spec §5.1 y §9.4; DEC-56 y 68. `tid` y `oid` sintéticos.

const UI_A = OrganizationData::ORG_A;
const UI_B = OrganizationData::ORG_B;
const UI_OTHER_OID = '00000000-0000-4000-8000-0000000000a2';

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    $user = function (int $organization, string $email): int {
        $person = CoreData::seed('people', $organization, CoreData::person());

        return CoreData::seed('users', $organization, CoreData::user($person, ['email' => $email, 'email_normalized' => $email]));
    };
    $this->userA = $user(UI_A, 'persona.a1@example.com');
    $this->otherUserA = $user(UI_A, 'persona.a2@example.com');
    $this->userB = $user(UI_B, 'persona.b1@example.com');
});

/** @param  array<string, mixed>  $overrides */
function identityState(int $userId, array $overrides = []): string
{
    return CoreData::state(fn () => DB::table('user_identities')->insert(CoreData::identity($userId, $overrides)));
}

const UI_LOCAL = ['provider' => 'local', 'entra_tenant_id' => null, 'entra_object_id' => null];

it('REQ-AUTH-004 · una identidad local no lleva tid ni oid, y una entra lleva los dos', function (array $overrides) {
    inOrganization(UI_A, function () use ($overrides) {
        expect(identityState($this->userA, $overrides))->toBe('23514');
    });
})->with([
    'local con tid y oid' => [['provider' => 'local']],
    'local con tid' => [['provider' => 'local', 'entra_object_id' => null]],
    'local con oid' => [['provider' => 'local', 'entra_tenant_id' => null]],
    'entra sin tid' => [['entra_tenant_id' => null]],
    'entra sin oid' => [['entra_object_id' => null]],
    'entra sin ninguno' => [['entra_tenant_id' => null, 'entra_object_id' => null]],
    'proveedor desconocido sin identificadores' => [['provider' => 'otro', 'entra_tenant_id' => null, 'entra_object_id' => null]],
    'proveedor desconocido con identificadores' => [['provider' => 'otro']],
]);

it('REQ-AUTH-005 · un usuario tiene como mucho una identidad por proveedor, y la local y la entra conviven', function () {
    inOrganization(UI_A, function () {
        expect(identityState($this->userA))->toBe('ok')
            ->and(identityState($this->userA, ['entra_object_id' => UI_OTHER_OID]))->toBe('23505')
            ->and(identityState($this->userA, UI_LOCAL))->toBe('ok')
            ->and(identityState($this->userA, UI_LOCAL))->toBe('23505')
            // Los dos NULL de las identidades locales no colisionan entre usuarios.
            ->and(identityState($this->otherUserA, UI_LOCAL))->toBe('ok');
    });
});

it('REQ-AUTH-006 · la pareja tid+oid es única en toda la plataforma (DEC-68)', function () {
    CoreData::seed('user_identities', UI_A, CoreData::identity($this->userA));

    inOrganization(UI_B, fn () => expect(identityState($this->userB))->toBe('23505')
        ->and(identityState($this->userB, ['entra_object_id' => UI_OTHER_OID]))->toBe('ok'));
    inOrganization(UI_A, fn () => expect(identityState($this->otherUserA))->toBe('23505'));
});

it('REQ-AUTH-001 · una identidad no apunta a un usuario de otra organización (FK compuesta)', function () {
    inOrganization(UI_A, function () {
        expect(identityState($this->userB))->toBe('23503');
    });
});

it('REQ-CORE-061 · horarios_app desvincula (borra) identidades de su organización, pero no cambia id, public_id, organization_id ni created_at', function () {
    CoreData::seed('user_identities', UI_A, CoreData::identity($this->userA));

    inOrganization(UI_B, fn () => expect(DB::table('user_identities')->count())->toBe(0)
        ->and(DB::table('user_identities')->delete())->toBe(0));
    expect(DB::table('user_identities')->count())->toBe(0);   // sin contexto, ninguna fila
    foreach (['pgsql_platform', 'pgsql_resolver'] as $connection) {
        expect(CoreData::state(fn () => DB::connection($connection)->select('select count(*) from user_identities'), $connection))->toBe('42501');
    }

    inOrganization(UI_A, function () {
        foreach (['id' => '999999', 'public_id' => '01m99999999999999999999999', 'organization_id' => (string) UI_B, 'created_at' => '2020-01-01 00:00:00+00'] as $column => $value) {
            expect(CoreData::state(fn () => DB::table('user_identities')->update([$column => $value])))->toBe('42501', $column);
        }
        expect(DB::table('user_identities')->update(['linked_at' => '2026-12-08 11:00:00+00']))->toBe(1)
            ->and(DB::table('user_identities')->delete())->toBe(1);
    });
});

it('REQ-CORE-061 · REQ-AUTH-006 · horarios_app no reapunta una identidad ni cambia su proveedor, tid u oid (DEC-91)', function () {
    CoreData::seed('user_identities', UI_A, CoreData::identity($this->userA));

    inOrganization(UI_A, function () {
        $changes = ['user_id' => $this->otherUserA, 'provider' => 'local', 'entra_tenant_id' => '00000000-0000-4000-8000-00000000000b', 'entra_object_id' => UI_OTHER_OID];
        foreach ($changes as $column => $value) {
            expect(CoreData::state(fn () => DB::table('user_identities')->update([$column => $value])))->toBe('42501', $column);
        }
        expect(DB::table('user_identities')->value('user_id'))->toBe($this->userA);
    });
});

it('REQ-CORE-074 · en una organización archivada no se vinculan, cambian ni desvinculan identidades', function () {
    CoreData::seed('user_identities', UI_A, CoreData::identity($this->userA));
    OrganizationData::setStatus(UI_A, 'archivada');

    inOrganization(UI_A, function () {
        expect(identityState($this->userA, UI_LOCAL))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('user_identities')->update(['linked_at' => '2026-12-08 11:00:00+00'])))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('user_identities')->delete()))->toBe('55000')
            ->and(DB::table('user_identities')->count())->toBe(1);
    });
});
