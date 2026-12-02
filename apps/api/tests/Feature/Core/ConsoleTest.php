<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\Console\ProbeOrganizationCommand;
use Tests\Support\ProbeData;

// Paso 0.7 · Comandos de organización con --organization=<public_id> (INV-001, INV-015). Spec §11.8.

const CO_A = ProbeData::ORG_A;
const CO_B = ProbeData::ORG_B;

beforeEach(function () {
    ProbeData::seed();
    Artisan::registerCommand(new ProbeOrganizationCommand);
});

/** Ejecuta el comando registrando las consultas que tocan datos de negocio (probe_parents/probe_children). */
function runProbeCommand(array $arguments): array
{
    $touched = [];
    DB::listen(function ($query) use (&$touched) {
        if (preg_match('/probe_(parents|children)/', $query->sql)) {
            $touched[] = $query->sql;
        }
    });

    $exit = Artisan::call('probe:organization', $arguments);

    return [$exit, Artisan::output(), $touched];
}

it('REQ-CORE-018 · sin --organization el comando termina con código distinto de cero sin leer ni escribir', function () {
    [$exit, $output, $touched] = runProbeCommand(['--write' => 'NO-DEBE-EXISTIR']);

    expect($exit)->not->toBe(0)
        ->and($touched)->toBe([])
        ->and($output)->not->toContain(ProbeData::SENTINEL_A)
        ->and($output)->not->toContain(ProbeData::SENTINEL_B);

    inOrganization(CO_A, fn () => expect(DB::table('probe_parents')->where('code', 'NO-DEBE-EXISTIR')->count())->toBe(0));
});

it('REQ-CORE-048 · un public_id inexistente o de formato inválido termina con código distinto de cero sin leer ni escribir', function (string $publicId) {
    [$exit, , $touched] = runProbeCommand(['--organization' => $publicId, '--write' => 'NO-DEBE-EXISTIR']);

    expect($exit)->not->toBe(0)->and($touched)->toBe([]);

    foreach ([CO_A, CO_B] as $org) {
        inOrganization($org, fn () => expect(DB::table('probe_parents')->where('code', 'NO-DEBE-EXISTIR')->count())->toBe(0));
    }
})->with([
    'inexistente (ULID válido)' => ['01K00000000000000000009999'],
    'formato inválido' => ['no-es-un-ulid'],
    'ID interno en vez de public_id' => ['101'],
]);

it('REQ-CORE-049 · con el public_id de A el comando solo lee y escribe filas de A', function () {
    [$exit, $output] = runProbeCommand(['--organization' => ProbeData::organizationPublicId(CO_A), '--write' => 'ESCRITA-POR-CLI']);

    expect($exit)->toBe(0)
        ->and($output)->toContain(ProbeData::SENTINEL_A)
        ->and($output)->not->toContain(ProbeData::SENTINEL_B)
        ->and(substr_count($output, '|'))->toBe(4);   // 3 de A + la escrita

    inOrganization(CO_A, fn () => expect(DB::table('probe_parents')->where('code', 'ESCRITA-POR-CLI')->count())->toBe(1));
    inOrganization(CO_B, fn () => expect(DB::table('probe_parents')->where('code', 'ESCRITA-POR-CLI')->count())->toBe(0)
        ->and(DB::table('probe_parents')->count())->toBe(3));
});
