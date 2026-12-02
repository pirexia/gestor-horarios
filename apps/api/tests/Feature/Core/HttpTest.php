<?php

use Symfony\Component\Process\Process;
use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Support\ProbeData;

// Paso 0.7 · Rutas de prueba y middleware HTTP con resolutor de prueba (INV-001, INV-015). Spec §11.9.

const H_A = ProbeData::ORG_A;
const H_B = ProbeData::ORG_B;

beforeEach(function () {
    ProbeData::seed();
    config(['app.debug' => false]); // sin traza: las respuestas 404 se comparan byte a byte
});

function actAs(?int $organizationId): void
{
    app(TestingOrganizationState::class)->set($organizationId);
}

it('REQ-CORE-051 · el listado solo contiene filas de A y el detalle de una fila de B responde 404, igual que una inexistente', function () {
    actAs(H_A);
    $list = $this->getJson('/api/_testing/probe-parents');

    $list->assertOk();
    expect(collect($list->json('data'))->pluck('secret_note')->unique()->values()->all())->toBe([ProbeData::SENTINEL_A])
        ->and($list->json('data'))->toHaveCount(3)
        ->and($list->getContent())->not->toContain(ProbeData::SENTINEL_B);

    $own = $this->getJson('/api/_testing/probe-parents/'.ProbeData::parentPublicId(H_A, 0));
    $own->assertOk()->assertJsonPath('data.code', 'P-1');

    $foreign = $this->getJson('/api/_testing/probe-parents/'.ProbeData::parentPublicId(H_B, 0));
    $missing = $this->getJson('/api/_testing/probe-parents/'.ProbeData::parentPublicId(999, 9));

    $foreign->assertNotFound();
    $missing->assertNotFound();
    expect($foreign->getContent())->toBe($missing->getContent())->and($foreign->getContent())->not->toContain(ProbeData::SENTINEL_B);

    // Y como B, lo contrario.
    actAs(H_B);
    $listB = $this->getJson('/api/_testing/probe-parents');
    expect(collect($listB->json('data'))->pluck('secret_note')->unique()->values()->all())->toBe([ProbeData::SENTINEL_B]);
    $this->getJson('/api/_testing/probe-parents/'.ProbeData::parentPublicId(H_A, 0))->assertNotFound();
});

it('REQ-CORE-052 · sin organización resuelta no se devuelve ningún dato de organización', function () {
    actAs(null);

    foreach (['/api/_testing/probe-parents', '/api/_testing/probe-parents/'.ProbeData::parentPublicId(H_A, 0)] as $url) {
        $response = $this->getJson($url);
        $response->assertUnauthorized();
        expect($response->getContent())->not->toContain(ProbeData::SENTINEL_A)->not->toContain(ProbeData::SENTINEL_B)
            ->and($response->getContent())->not->toContain('P-1');
    }
});

it('REQ-CORE-051 · la organización no se toma de la petición: una cabecera o parámetro del cliente no la cambia', function () {
    actAs(H_A);

    $response = $this->withHeaders(['X-Organization-Id' => (string) H_B, 'X-Organization' => ProbeData::organizationPublicId(H_B)])
        ->getJson('/api/_testing/probe-parents?organization_id='.H_B.'&organization='.ProbeData::organizationPublicId(H_B));

    $response->assertOk();
    expect($response->getContent())->toContain(ProbeData::SENTINEL_A)->not->toContain(ProbeData::SENTINEL_B);
});

/** @return list<string> URIs de las rutas de prueba que lista `route:list` en el entorno indicado. */
function testingRoutesIn(string $environment): array
{
    $process = new Process(
        [PHP_BINARY, 'artisan', 'route:list', '--json', '--path=_testing', '--env='.$environment],
        base_path(),
        ['APP_ENV' => $environment],
    );
    $process->mustRun();

    return array_column(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR), 'uri');
}

it('REQ-CORE-050 · las rutas de prueba existen en testing y no existen en ningún otro entorno', function (string $environment) {
    expect(testingRoutesIn('testing'))->not->toBe([])   // control positivo: el listado sabe verlas
        ->and(testingRoutesIn($environment))->toBe([]);
})->with(['production', 'local', 'staging']);

it('REQ-CORE-050 · el resolutor de prueba solo se registra con APP_ENV=testing', function () {
    $script = 'echo get_class(app(App\\Support\\Organization\\RequestOrganizationResolver::class));';
    $resolverIn = function (string $environment) use ($script): string {
        $process = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute='.$script, '--env='.$environment], base_path(), ['APP_ENV' => $environment]);
        $process->mustRun();

        return trim($process->getOutput());
    };

    expect($resolverIn('testing'))->toContain('TestingRequestOrganizationResolver')
        ->and($resolverIn('production'))->toContain('DenyingRequestOrganizationResolver');
});
