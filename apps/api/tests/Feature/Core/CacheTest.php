<?php

use App\Support\Organization\OrganizationContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\Support\ProbeData;

// Paso 0.7 · Caché y bloqueos con prefijo de organización sobre Redis REAL (INV-001, INV-015). Spec §11.7.
//
// phpunit.xml fuerza CACHE_STORE=array: aquí se activa el almacén `redis` (base 15, solo de tests) y se descartan los
// almacenes ya resueltos, porque cada uno guarda su prefijo al resolverse (ADR-002 §8).

const CA = ProbeData::ORG_A;
const CB = ProbeData::ORG_B;

/** Clave física (sin el prefijo del cliente Redis, que phpredis aplica solo). */
function physicalKeyExists(string $key): bool
{
    return (int) Redis::connection('cache')->exists($key) === 1;
}

beforeEach(function () {
    config(['cache.default' => 'redis']);
    Cache::forgetDriver();
    app()->forgetInstance('cache.store');
    Redis::connection('cache')->flushdb();
});

afterEach(function () {
    Redis::connection('cache')->flushdb();
});

it('REQ-CORE-016 · la misma clave lógica guarda valores distintos por organización con clave física o{id}: y borrar en A no toca B', function () {
    inOrganization(CA, fn () => Cache::put('informe', 'valor-de-A', 60));
    inOrganization(CB, fn () => Cache::put('informe', 'valor-de-B', 60));

    expect(inOrganization(CA, fn () => Cache::get('informe')))->toBe('valor-de-A')
        ->and(inOrganization(CB, fn () => Cache::get('informe')))->toBe('valor-de-B')
        ->and(physicalKeyExists('horarios:o'.CA.':informe'))->toBeTrue()
        ->and(physicalKeyExists('horarios:o'.CB.':informe'))->toBeTrue()
        ->and(inOrganization(CA, fn () => Cache::getStore()->getPrefix()))->toBe('horarios:o'.CA.':');

    inOrganization(CA, fn () => Cache::forget('informe'));

    expect(inOrganization(CA, fn () => Cache::get('informe')))->toBeNull()
        ->and(inOrganization(CB, fn () => Cache::get('informe')))->toBe('valor-de-B')
        ->and(physicalKeyExists('horarios:o'.CB.':informe'))->toBeTrue();
});

it('REQ-CORE-047 · sin contexto la clave lleva platform:, no es legible desde A ni B, y vuelve a usarse tras salir de un contexto', function () {
    Cache::put('config-global', 'plataforma', 60);

    expect(physicalKeyExists('horarios:platform:config-global'))->toBeTrue()
        ->and(Cache::getStore()->getPrefix())->toBe('horarios:platform:')
        ->and(inOrganization(CA, fn () => Cache::get('config-global')))->toBeNull()
        ->and(inOrganization(CB, fn () => Cache::get('config-global')))->toBeNull();

    // Tras salir de A, la siguiente escritura sin contexto vuelve a platform:
    inOrganization(CA, fn () => Cache::put('otra', 'de-A', 60));
    Cache::put('otra', 'de-plataforma', 60);

    expect(Cache::get('otra'))->toBe('de-plataforma')
        ->and(physicalKeyExists('horarios:platform:otra'))->toBeTrue()
        ->and(inOrganization(CA, fn () => Cache::get('otra')))->toBe('de-A')
        ->and(app(OrganizationContext::class)->cachePrefix())->toBe('horarios:platform:');
});

it('REQ-CORE-017 · un bloqueo con el mismo identificador lógico es independiente por organización y exclusivo dentro de una', function () {
    $lockA1 = inOrganization(CA, fn () => tap(Cache::lock('generar-cuadrante', 30), fn ($lock) => expect($lock->get())->toBeTrue()));
    $lockB = inOrganization(CB, fn () => tap(Cache::lock('generar-cuadrante', 30), fn ($lock) => expect($lock->get())->toBeTrue()));
    $lockA2 = inOrganization(CA, fn () => Cache::lock('generar-cuadrante', 30));

    expect($lockA2->get())->toBeFalse();   // el segundo bloqueo en A respeta la exclusión

    $lockA1->release();
    $lockB->release();
});
