<?php

use Tests\Fixtures\Http\TestingOrganizationState;
use Tests\Support\ProbeData;

// Paso 0.7 · Middleware HTTP con la RLS DESACTIVADA: solo el scope y el contexto separan A de B (REQ-CORE-051; ADR-002 T-01).

beforeEach(function () {
    ProbeData::seedWithModels();
    $this->disableProbeRls();
    config(['app.debug' => false]);
});

it('REQ-CORE-051 · con la RLS desactivada el listado solo contiene filas de A y el detalle de una fila de B responde 404', function () {
    app(TestingOrganizationState::class)->set(ProbeData::ORG_A);

    $list = $this->getJson('/api/_testing/probe-parents');
    $list->assertOk();
    expect($list->json('data'))->toHaveCount(3)
        ->and($list->getContent())->toContain(ProbeData::SENTINEL_A)->not->toContain(ProbeData::SENTINEL_B);

    $foreign = $this->getJson('/api/_testing/probe-parents/'.ProbeData::parentPublicId(ProbeData::ORG_B, 0));
    $missing = $this->getJson('/api/_testing/probe-parents/'.ProbeData::parentPublicId(999, 9));
    $foreign->assertNotFound();
    expect($foreign->getContent())->toBe($missing->getContent());
});
