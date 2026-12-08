<?php

use App\Support\Organization\ActiveOrganizations;
use App\Support\Organization\DatabaseActiveOrganizations;
use App\Support\Queue\OrganizationDispatcher;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Queue\ProbeOrganizationJob;
use Tests\Support\OrganizationData;

// Paso 0.8 · Enumerador real sobre `organizations` (INV-001, INV-012, INV-015). REQ-CORE-074 y 019; DEC-76 y DEC-77.

beforeEach(function () {
    // Se crean desordenadas y con la activa de mayor ID primero: la salida va ordenada.
    foreach ([605 => 'activa', 602 => 'suspendida', 603 => 'archivada', 604 => 'en_purga', 601 => 'activa'] as $id => $status) {
        OrganizationData::create($id, $status);
    }
    app()->bind(ActiveOrganizations::class, DatabaseActiveOrganizations::class);
});
afterEach(function () {
    DB::purge('pgsql_platform');
    OrganizationData::purge();
});

it('REQ-CORE-074 · solo enumera las organizaciones activa, ordenadas por ID, con la conexión de plataforma', function () {
    expect(app(ActiveOrganizations::class)->ids())->toBe([601, 605]);
});

it('REQ-CORE-074 · una tarea por organización no despacha nada para las suspendidas, archivadas ni en purga', function () {
    $count = app(OrganizationDispatcher::class)->dispatchForEach(fn () => new ProbeOrganizationJob('record'));

    expect($count)->toBe(2)
        ->and(array_map(fn (object $row): int => json_decode($row->payload, true)['organization_id'], $this->pendingJobs()))->toBe([601, 605]);
});
