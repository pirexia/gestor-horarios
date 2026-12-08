<?php

use App\Support\Organization\DatabaseOrganizationResolver;
use App\Support\Organization\OrganizationResolver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\OrganizationData;

// Paso 0.8 · Comando REAL de `app/` con `--organization` contra una organización real de `organizations` (issue #34;
// REQ-CORE-073). INV-001, INV-015.

const PR_A = OrganizationData::ORG_A;
const PR_B = OrganizationData::ORG_B;

beforeEach(function () {
    OrganizationData::createPair();
    app()->bind(OrganizationResolver::class, DatabaseOrganizationResolver::class);
    $row = fn (int $organization) => ['queue' => 'default', 'payload' => '{"organization_id":'.$organization.',"data":{}}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()];
    DB::connection('pgsql_owner')->table('jobs')->insert([$row(PR_A), $row(PR_B)]);
});
afterEach(fn () => OrganizationData::purge());

/** @return list<int> */
function queuedOrganizations(object $test): array
{
    return array_map(fn (object $row): int => json_decode($row->payload, true)['organization_id'], $test->pendingJobs());
}

it('REQ-CORE-073 · organizations:purge-queue resuelve A en organizations y opera solo sobre A', function () {
    $exit = Artisan::call('organizations:purge-queue', ['--organization' => OrganizationData::publicId(PR_A), '--force' => true]);

    expect($exit)->toBe(0)->and(queuedOrganizations($this))->toBe([PR_B]);
});

it('REQ-CORE-073 · con un public_id que no existe (o en mayúsculas) termina con código distinto de cero sin tocar nada', function (string $publicId) {
    $exit = Artisan::call('organizations:purge-queue', ['--organization' => $publicId, '--force' => true]);

    expect($exit)->not->toBe(0)
        ->and(Artisan::output())->toContain(__('organizations.console.not_found'))
        ->and(queuedOrganizations($this))->toBe([PR_A, PR_B]);
})->with([
    'inexistente' => ['01k00000000000000000009999'],
    'mayúsculas' => [strtoupper(OrganizationData::publicId(PR_A))],
]);
