<?php

use App\Support\Organization\Cache\OrganizationCacheGuard;
use App\Support\Organization\OrganizationContext;
use Illuminate\Cache\RateLimiter;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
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

/** Nombres lógicos de bloqueo que usan los tests: viven en la conexión `default` (REDIS_CACHE_LOCK_CONNECTION), no en la 15. */
const LOCK_NAMES = ['generar-cuadrante', 'retenido'];

/** Vaciado seguro (sec#8): solo la base 15 de tests, comprobada antes de `flushdb`, y los bloqueos a mano. */
function cleanTestRedis(): void
{
    $cache = Redis::connection('cache');
    expect((int) $cache->client()->getDbNum())->toBe(15);   // nunca vaciar otra base por un error de configuración
    $cache->flushdb();

    foreach ([CA, CB] as $organization) {
        foreach (LOCK_NAMES as $name) {
            Redis::connection('default')->del('horarios:o'.$organization.':'.$name);
        }
    }
    foreach (LOCK_NAMES as $name) {
        Redis::connection('default')->del('horarios:platform:'.$name);
    }
}

beforeEach(function () {
    config(['cache.default' => 'redis', 'cache.limiter' => 'redis']);
    Cache::forgetDriver();
    app()->forgetInstance('cache.store');
    app()->forgetInstance(RateLimiter::class);
    cleanTestRedis();
});

afterEach(function () {
    cleanTestRedis();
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

it('REQ-CORE-016 · un repositorio de caché inyectado y retenido ANTES de runFor usa el contexto vigente en cada operación, también después', function () {
    $service = new class(app(CacheRepository::class))
    {
        public function __construct(public readonly CacheRepository $cache) {}
    };

    inOrganization(CA, fn () => $service->cache->put('retenido', 'de-A', 60));
    inOrganization(CB, fn () => $service->cache->put('retenido', 'de-B', 60));
    $service->cache->put('retenido', 'de-plataforma', 60);   // tras salir: de nuevo platform:

    expect(physicalKeyExists('horarios:o'.CA.':retenido'))->toBeTrue()
        ->and(physicalKeyExists('horarios:o'.CB.':retenido'))->toBeTrue()
        ->and(physicalKeyExists('horarios:platform:retenido'))->toBeTrue()
        ->and(physicalKeyExists('horarios:retenido'))->toBeFalse()
        ->and(inOrganization(CA, fn () => $service->cache->get('retenido')))->toBe('de-A')
        ->and($service->cache->get('retenido'))->toBe('de-plataforma');
});

it('REQ-CORE-016 · el limitador de tasa resuelto ANTES de runFor cuenta por organización y no mezcla clave física entre contextos', function () {
    $limiter = app(RateLimiter::class);   // retiene su Repository desde aquí

    inOrganization(CA, fn () => $limiter->hit('intentos', 60));
    inOrganization(CA, fn () => $limiter->hit('intentos', 60));
    inOrganization(CB, fn () => $limiter->hit('intentos', 60));

    expect(physicalKeyExists('horarios:o'.CA.':intentos'))->toBeTrue()
        ->and(physicalKeyExists('horarios:o'.CB.':intentos'))->toBeTrue()
        ->and(physicalKeyExists('horarios:intentos'))->toBeFalse()
        ->and((int) inOrganization(CA, fn () => $limiter->attempts('intentos')))->toBe(2)
        ->and((int) inOrganization(CB, fn () => $limiter->attempts('intentos')))->toBe(1)
        ->and((int) $limiter->attempts('intentos'))->toBe(0);   // sin contexto: platform:, donde nadie ha contado
});

it('REQ-CORE-017 · un bloqueo creado con un repositorio retenido antes de runFor hereda el prefijo del contexto vigente', function () {
    $held = app(CacheRepository::class);

    $lock = inOrganization(CA, fn () => tap($held->lock('retenido', 30), fn ($l) => expect($l->get())->toBeTrue()));

    expect(Redis::connection('default')->exists('horarios:o'.CA.':retenido'))->toBe(1)
        ->and(Redis::connection('default')->exists('horarios:retenido'))->toBe(0)
        ->and(inOrganization(CB, fn () => $held->lock('retenido', 30)->get()))->toBeTrue();   // B no ve el bloqueo de A

    $lock->release();
    inOrganization(CB, fn () => $held->lock('retenido', 30)->forceRelease());
});

// --- Lista blanca de drivers (DEC-26) ---------------------------------------------------------------------------------

/** @param array<string, array<string, string>> $stores */
function cacheConfig(string $default, array $stores, ?string $limiter = null, ?string $sessionStore = null): ConfigRepository
{
    return new ConfigRepository(['cache' => ['default' => $default, 'limiter' => $limiter, 'stores' => $stores], 'session' => ['store' => $sessionStore]]);
}

const ALL_STORES = [
    'redis' => ['driver' => 'redis'], 'database' => ['driver' => 'database'], 'array' => ['driver' => 'array'],
    'file' => ['driver' => 'file'], 'memcached' => ['driver' => 'memcached'], 'failover' => ['driver' => 'failover'],
];

it('REQ-CORE-016 · la guarda de drivers admite redis y database en todo entorno y rechaza el resto fuera de testing', function (string $store, string $environment, bool $allowed) {
    $call = fn () => OrganizationCacheGuard::assert(cacheConfig($store, ALL_STORES), $environment);

    $allowed ? expect($call)->not->toThrow(RuntimeException::class) : expect($call)->toThrow(RuntimeException::class);
})->with([
    ['redis', 'production', true], ['database', 'production', true], ['redis', 'local', true],
    ['array', 'production', false], ['array', 'local', false], ['array', 'staging', false], ['array', 'testing', true],
    ['file', 'production', false], ['file', 'testing', false], ['memcached', 'local', false], ['failover', 'production', false],
]);

it('REQ-CORE-016 · la guarda también vigila el almacén del limitador de tasa y un almacén sin driver', function () {
    expect(fn () => OrganizationCacheGuard::assert(cacheConfig('redis', ALL_STORES, 'file'), 'production'))->toThrow(RuntimeException::class)
        ->and(fn () => OrganizationCacheGuard::assert(cacheConfig('redis', ALL_STORES, 'redis'), 'production'))->not->toThrow(RuntimeException::class)
        ->and(fn () => OrganizationCacheGuard::assert(cacheConfig('inexistente', ALL_STORES), 'production'))->toThrow(RuntimeException::class);
});

it('REQ-CORE-016 · la guarda vigila también el almacén de las sesiones respaldadas por caché (session.store) y cualquier almacén referenciado', function () {
    $check = fn (?string $session, string $environment = 'production') => fn () => OrganizationCacheGuard::assert(cacheConfig('redis', ALL_STORES, null, $session), $environment);

    expect($check(null))->not->toThrow(RuntimeException::class)             // sin session.store: nada que vigilar
        ->and($check('database'))->not->toThrow(RuntimeException::class)
        ->and($check('redis'))->not->toThrow(RuntimeException::class)
        ->and($check('file'))->toThrow(RuntimeException::class)
        ->and($check('memcached'))->toThrow(RuntimeException::class)
        ->and($check('failover'))->toThrow(RuntimeException::class)
        ->and($check('inexistente'))->toThrow(RuntimeException::class)
        ->and($check('array'))->toThrow(RuntimeException::class)               // array fuera de testing
        ->and($check('array', 'testing'))->not->toThrow(RuntimeException::class);
});

it('REQ-CORE-016 · la configuración de la aplicación referencia solo almacenes admitidos y la guarda la valida con el entorno real', function () {
    // Los almacenes no admitidos existen en la configuración (Laravel fusiona los suyos por defecto): lo que los frena es la guarda.
    expect(config('cache.stores'))->toHaveKeys(['file', 'failover'])
        ->and(fn () => OrganizationCacheGuard::assert(config(), 'testing'))->not->toThrow(RuntimeException::class);

    config(['session.store' => 'file']);
    expect(fn () => OrganizationCacheGuard::assert(config(), 'testing'))->toThrow(RuntimeException::class);
});

it('REQ-CORE-016 · la aplicación arranca con el almacén por defecto de config/cache.php y falla con uno no admitido, en cada entorno', function (string $environment) {
    $boot = function (?string $store) use ($environment): Process {
        $env = ['APP_ENV' => $environment, 'CACHE_STORE' => $store ?? false];   // false = quitar la variable
        $process = new Process([PHP_BINARY, 'artisan', 'about', '--json', '--env='.$environment], base_path(), $env);
        $process->run();

        return $process;
    };

    expect($boot(null)->isSuccessful())->toBeTrue()          // el valor por defecto de config/cache.php es admitido
        ->and($boot('database')->isSuccessful())->toBeTrue()
        ->and($boot('file')->isSuccessful())->toBeFalse()
        ->and($boot('array')->isSuccessful())->toBe($environment === 'testing');
})->with(['production', 'local', 'staging', 'testing']);
