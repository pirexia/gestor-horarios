<?php

use Illuminate\Support\Facades\DB;
use Tests\Support\CoreData;
use Tests\Support\OrganizationData;

// Paso 0.8 · Tabla real `role_assignments` (INV-001, INV-002, INV-015). REQ-PERM-004 a 006, REQ-CORE-061 y 074.
// Spec §5.1 y §9.5; DEC-50, 64 y 71.

const RA_A = OrganizationData::ORG_A;
const RA_B = OrganizationData::ORG_B;

beforeEach(function () {
    $this->beforeApplicationDestroyed(fn () => OrganizationData::purge());
    OrganizationData::createPair();
    $seed = function (int $organization, string $email): array {
        $person = CoreData::seed('people', $organization, CoreData::person());

        return [
            CoreData::seed('users', $organization, CoreData::user($person, ['email' => $email, 'email_normalized' => $email])),
            CoreData::seed('roles', $organization, CoreData::role()),
            CoreData::seed('branches', $organization, CoreData::branch()),
        ];
    };
    [$this->userA, $this->roleA, $this->branchA] = $seed(RA_A, 'persona.a1@example.com');
    [$this->userB, $this->roleB, $this->branchB] = $seed(RA_B, 'persona.b1@example.com');
});

/** @param  array<string, mixed>  $overrides */
function assignmentState(int $userId, int $roleId, array $overrides = []): string
{
    return CoreData::state(fn () => DB::table('role_assignments')->insert(CoreData::assignment($userId, $roleId, $overrides)));
}

it('REQ-PERM-004 · el ancla es la organización sin branch, o un branch con branch_id', function () {
    inOrganization(RA_A, function () {
        expect(assignmentState($this->userA, $this->roleA, ['anchor_type' => 'branch']))->toBe('23514')
            ->and(assignmentState($this->userA, $this->roleA, ['branch_id' => $this->branchA]))->toBe('23514')
            ->and(assignmentState($this->userA, $this->roleA))->toBe('ok')
            ->and(assignmentState($this->userA, $this->roleA, ['anchor_type' => 'branch', 'branch_id' => $this->branchA]))->toBe('ok');
    });
});

it('REQ-PERM-004 · el branch, el usuario y el rol son de la misma organización (FK compuestas)', function () {
    inOrganization(RA_A, function () {
        expect(assignmentState($this->userA, $this->roleA, ['anchor_type' => 'branch', 'branch_id' => $this->branchB]))->toBe('23503')
            ->and(assignmentState($this->userB, $this->roleA))->toBe('23503')
            ->and(assignmentState($this->userA, $this->roleB))->toBe('23503');
    });
});

it('REQ-PERM-004 · la FK compuesta rechaza un branch de otra organización también a horarios_platform', function () {
    CoreData::withGrants([
        ['horarios_platform', 'role_assignments', 'insert'],
        ['horarios_platform', 'role_assignments_id_seq', 'usage'],
    ], function () {
        $row = CoreData::assignment($this->userA, $this->roleA, ['organization_id' => RA_A, 'anchor_type' => 'branch', 'branch_id' => $this->branchB]);

        expect(CoreData::state(fn () => DB::connection('pgsql_platform')->table('role_assignments')->insert($row), 'pgsql_platform'))->toBe('23503');
    });
});

it('REQ-PERM-005 · el ancla equipo no se admite antes del 1.9 (DEC-71)', function (string $anchor) {
    inOrganization(RA_A, function () use ($anchor) {
        expect(assignmentState($this->userA, $this->roleA, ['anchor_type' => $anchor]))->toBe('23514');
    });
})->with(['equipo', 'propio', 'todo']);

it('REQ-PERM-006 · una asignación no se repite, tampoco la de organización con branch_id nulo (NULLS NOT DISTINCT)', function () {
    inOrganization(RA_A, function () {
        $branch = ['anchor_type' => 'branch', 'branch_id' => $this->branchA];

        expect(assignmentState($this->userA, $this->roleA))->toBe('ok')
            ->and(assignmentState($this->userA, $this->roleA))->toBe('23505')
            ->and(assignmentState($this->userA, $this->roleA, $branch))->toBe('ok')
            ->and(assignmentState($this->userA, $this->roleA, $branch))->toBe('23505');
    });
});

it('REQ-CORE-061 · una asignación no se actualiza: se revoca y se crea otra', function () {
    inOrganization(RA_A, function () {
        expect(assignmentState($this->userA, $this->roleA))->toBe('ok');

        $changes = ['user_id' => $this->userA, 'role_id' => $this->roleA, 'anchor_type' => 'branch', 'branch_id' => $this->branchA, 'updated_at' => '2026-12-08 10:00:00+00'];
        foreach ($changes as $column => $value) {
            expect(CoreData::state(fn () => DB::table('role_assignments')->update([$column => $value])))->toBe('42501', $column);
        }
        expect(DB::table('role_assignments')->delete())->toBe(1)
            ->and(assignmentState($this->userA, $this->roleA))->toBe('ok');
    });
});

it('REQ-CORE-061 · cada organización solo ve y revoca sus asignaciones; plataforma y resolutor no tienen acceso', function () {
    CoreData::seed('role_assignments', RA_A, CoreData::assignment($this->userA, $this->roleA));

    inOrganization(RA_B, fn () => expect(DB::table('role_assignments')->count())->toBe(0)
        ->and(DB::table('role_assignments')->delete())->toBe(0));
    expect(DB::table('role_assignments')->count())->toBe(0);   // sin contexto, ninguna fila
    foreach (['pgsql_platform', 'pgsql_resolver'] as $connection) {
        expect(CoreData::state(fn () => DB::connection($connection)->select('select count(*) from role_assignments'), $connection))->toBe('42501');
    }
});

it('REQ-CORE-074 · en una organización archivada no se asignan ni se revocan roles', function () {
    CoreData::seed('role_assignments', RA_A, CoreData::assignment($this->userA, $this->roleA));
    OrganizationData::setStatus(RA_A, 'archivada');

    inOrganization(RA_A, function () {
        expect(assignmentState($this->userA, $this->roleA, ['anchor_type' => 'branch', 'branch_id' => $this->branchA]))->toBe('55000')
            ->and(CoreData::state(fn () => DB::table('role_assignments')->delete()))->toBe('55000')
            ->and(DB::table('role_assignments')->count())->toBe(1);
    });
});
