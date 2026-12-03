<?php

use App\Support\Database\DatabasePing;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

// D-34: GET /api/health con respuesta mínima; INV-002: público a propósito.

it('responde ok cuando PostgreSQL y Redis funcionan', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertExactJson(['status' => 'ok']);
});

it('responde 503 sin detalle cuando falla la base de datos', function () {
    $this->mock(DatabasePing::class)->shouldReceive('ping')->once()->andThrow(new RuntimeException('secreto-interno'));
    Log::spy();

    $response = $this->getJson('/api/health')
        ->assertStatus(503)
        ->assertExactJson(['status' => 'unavailable']);

    expect($response->getContent())->not->toContain('secreto-interno');
    Log::shouldHaveReceived('error')->once();
});

it('responde 503 cuando falla Redis', function () {
    Redis::shouldReceive('connection')->once()->andThrow(new RuntimeException('redis caído'));

    $this->getJson('/api/health')
        ->assertStatus(503)
        ->assertExactJson(['status' => 'unavailable']);
});
