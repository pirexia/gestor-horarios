<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\SecurityHeaders;
use App\Support\Database\DatabasePing;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

// Paso 0.12 · REQ-CORE-935 (T) · Cabeceras de seguridad de la API en TODAS las respuestas, también `/api/health`, un 404 y un 500
// (spec 0.12 §6.7). Quitar el middleware de `bootstrap/app.php` pone en rojo todos estos tests.

/** Las cabeceras de §6.7 para respuestas JSON de la API. */
function assertSecurityHeaders(TestResponse $response): void
{
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; frame-ancestors 'none'")
        ->and($response->headers->get('Referrer-Policy'))->toBe('same-origin')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');   // el framework puede añadir `, private`
}

it('REQ-CORE-935 · /api/health (200) lleva las cabeceras de seguridad', function () {
    $response = $this->getJson('/api/health')->assertOk();

    assertSecurityHeaders($response);
});

it('REQ-CORE-935 · /api/health (503) lleva las cabeceras de seguridad', function () {
    $this->mock(DatabasePing::class)->shouldReceive('ping')->once()->andThrow(new RuntimeException('caída'));

    assertSecurityHeaders($this->getJson('/api/health')->assertStatus(503));
});

it('REQ-CORE-935 · un 404 de ruta inexistente lleva las cabeceras de seguridad', function () {
    assertSecurityHeaders($this->getJson('/api/no-existe')->assertNotFound());
});

it('REQ-CORE-935 · un 405 lleva las cabeceras de seguridad', function () {
    assertSecurityHeaders($this->postJson('/api/health')->assertStatus(405));
});

it('REQ-CORE-935 · un 500 (excepción no controlada en un controlador) lleva las cabeceras de seguridad', function () {
    Route::get('/api/_testing-cabeceras-500', static function (): never {
        throw new RuntimeException('fallo de prueba');
    });

    assertSecurityHeaders($this->getJson('/api/_testing-cabeceras-500')->assertStatus(500));
});

it('REQ-CORE-935 · el middleware es global y va justo después de AssignRequestId, que sigue siendo la primera de la pila (ADR-004 §6)', function () {
    $global = app(Kernel::class)->getGlobalMiddleware();

    expect($global[0])->toBe(AssignRequestId::class)
        ->and($global[1])->toBe(SecurityHeaders::class);
});
