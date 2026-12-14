<?php

use App\Support\Modules\ModuleRegistry;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\Support\Architecture\ModuleProbe;
use Tests\Support\Architecture\ModuleRules;
use Tests\Support\Architecture\ModuleSet;
use Tests\Support\Architecture\TestingRoutes;

// Paso 0.10 · REQ-CORE-907 · Toda ruta de módulo lleva permission: (DEC-131, DEC-142, DEC-147).

afterEach(fn () => ModuleProbe::removeAll());

/**
 * Violaciones de un conjunto de rutas de sonda, en un enrutador aparte (no en el de la aplicación).
 *
 * @param  array<string, bool>  $modules
 * @param  array<string, string>  $codes
 * @return list<string>
 */
function probeRouteViolations(Closure $register, ModuleProbe $probe, array $modules, array $codes, array $testingDeclared = []): array
{
    $router = new Router(app('events'), app());
    $register($router);

    return ModuleRules::routes($router->getRoutes()->getRoutes(), [$probe->set()], $modules, $codes, $testingDeclared);
}

it('REQ-CORE-907 · las rutas reales cumplen la regla y no es un verde vacío', function () {
    $sets = ModuleSet::project();
    [$essential, $codes] = ModuleRules::registryMaps(app(ModuleRegistry::class), $sets);
    $routes = app('router')->getRoutes()->getRoutes();
    $signatures = array_map(ModuleRules::signature(...), $routes);

    // Hay rutas que mirar: la pública de plataforma y las de prueba de aislamiento.
    expect($signatures)->toContain('GET api/health')
        ->and(count(array_filter($signatures, fn (string $s) => str_contains($s, ' api/_testing/'))))->toBeGreaterThan(5)
        ->and(ModuleRules::routes($routes, $sets, $essential, $codes, TestingRoutes::declared()))->toBe([]);
});

it('REQ-CORE-907 · la lista de rutas públicas de routes/api.php es cerrada: solo health', function () {
    expect(ModuleRules::PUBLIC_ROUTES)->toBe(['GET api/health']);
});

it('REQ-CORE-907 · la lista de rutas de prueba sale del fichero de TestingServiceProvider y la regla las conoce', function () {
    $declared = TestingRoutes::declared();

    expect($declared)->toContain('GET api/_testing/probe-parents', 'POST api/_testing/audit/items')
        ->and(count($declared))->toBeGreaterThan(10);
});

it('REQ-CORE-907 · una sonda válida (esencial y no esencial, con permission:) cumple', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta');
    $ctl = fn (string $m) => $probe->namespaceOf($m).'\\Http\\ThingController';

    $violations = probeRouteViolations(function (Router $router) use ($ctl) {
        $router->middleware(['permission:alpha.thing.ver'])->get('api/alpha/things', [$ctl('Alpha'), 'index']);
        $router->middleware(['api', 'module-enabled:BETA', 'permission:beta.thing.ver'])->get('api/beta/things', [$ctl('Beta'), 'index']);
        $router->middleware(['permission:core.thing.ver'])->get('api/health-like', fn () => 'x');
    }, $probe, [$probe->namespaceOf('Alpha') => true, $probe->namespaceOf('Beta') => false], [$probe->namespaceOf('Alpha') => 'ALPHA', $probe->namespaceOf('Beta') => 'BETA']);

    expect($violations)->toBe([]);
});

it('REQ-CORE-907 · control positivo: cada incumplimiento pone la regla en rojo', function (string $case, string $expected) {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta');
    $ctl = fn (string $m) => $probe->namespaceOf($m).'\\Http\\ThingController';
    $modules = [$probe->namespaceOf('Alpha') => true, $probe->namespaceOf('Beta') => false];
    $codes = [$probe->namespaceOf('Alpha') => 'ALPHA', $probe->namespaceOf('Beta') => 'BETA'];

    $register = match ($case) {
        'ruta de módulo sin permission' => fn (Router $r) => $r->get('api/alpha/things', [$ctl('Alpha'), 'index']),
        'orden invertido' => fn (Router $r) => $r->middleware(['permission:beta.thing.ver', 'module-enabled:BETA'])->get('api/beta/things', [$ctl('Beta'), 'index']),
        'no esencial sin module-enabled' => fn (Router $r) => $r->middleware(['permission:beta.thing.ver'])->get('api/beta/things', [$ctl('Beta'), 'index']),
        'module-enabled de otro módulo' => fn (Router $r) => $r->middleware(['module-enabled:ALPHA', 'permission:beta.thing.ver'])->get('api/beta/things', [$ctl('Beta'), 'index']),
        'module-enabled de un código inexistente' => fn (Router $r) => $r->middleware(['module-enabled:NOEXISTE', 'permission:beta.thing.ver'])->get('api/beta/things', [$ctl('Beta'), 'index']),
        'withoutMiddleware quita permission' => fn (Router $r) => $r->middleware('permission:alpha.thing.ver')->withoutMiddleware('permission')->get('api/alpha/things', [$ctl('Alpha'), 'index']),
        'permiso de otro módulo' => fn (Router $r) => $r->middleware(['module-enabled:BETA', 'permission:alpha.thing.ver'])->get('api/beta/things', [$ctl('Beta'), 'index']),
        'permission a secas' => fn (Router $r) => $r->middleware(['permission'])->get('api/alpha/things', [$ctl('Alpha'), 'index']),
        'clave de permiso mal formada' => fn (Router $r) => $r->middleware(['permission:AlphaThing'])->get('api/alpha/things', [$ctl('Alpha'), 'index']),
        'ruta pública nueva en routes/api.php' => fn (Router $r) => $r->get('api/ping', fn () => 'pong'),
        'ruta _testing fuera de TestingServiceProvider' => fn (Router $r) => $r->get('api/_testing/otra', fn () => 'x'),
        'ruta de módulo _testing sin permission' => fn (Router $r) => $r->get('api/_testing/zfix-things', [$ctl('Alpha'), 'index']),
    };

    $violations = probeRouteViolations($register, $probe, $modules, $codes);

    expect($violations)->not->toBe([])
        ->and(implode("\n", $violations))->toContain($expected);
})->with([
    ['ruta de módulo sin permission', 'sin permission:'],
    ['orden invertido', 'module-enabled va después de permission'],
    ['no esencial sin module-enabled', 'módulo no esencial sin module-enabled:BETA'],
    ['module-enabled de otro módulo', 'no es el módulo de su ruta'],
    ['module-enabled de un código inexistente', 'no es el código de ningún módulo'],
    ['withoutMiddleware quita permission', 'la ruta excluye middleware'],
    ['permiso de otro módulo', 'no es del módulo de su ruta (beta)'],
    ['permission a secas', 'permission sin clave de permiso'],
    ['clave de permiso mal formada', 'no tiene el formato módulo.recurso.acción'],
    ['ruta pública nueva en routes/api.php', 'GET api/ping: sin permission:'],
    ['ruta _testing fuera de TestingServiceProvider', 'api/_testing/otra: sin permission:'],
    ['ruta de módulo _testing sin permission', 'sin permission:'],
]);

it('REQ-CORE-907 · control positivo: una ruta con closure en el routes.php de un módulo no esencial sin module-enabled pone la regla en rojo; con él, no', function (bool $withEnabled) {
    $probe = ModuleProbe::create()->module('Beta');
    $middleware = $withEnabled ? "['module-enabled:BETA', 'permission:beta.thing.ver']" : "['permission:beta.thing.ver']";
    $probe->file('Beta', 'Http/routes.php', "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\nRoute::middleware({$middleware})->get('api/beta/closure', fn () => 'x');\n");
    $modules = [$probe->namespaceOf('Beta') => false];
    $codes = [$probe->namespaceOf('Beta') => 'BETA'];

    $violations = probeRouteViolations(fn (Router $r) => $r->middleware($withEnabled ? ['module-enabled:BETA', 'permission:beta.thing.ver'] : ['permission:beta.thing.ver'])->get('api/beta/closure', fn () => 'x'), $probe, $modules, $codes);

    $withEnabled
        ? expect($violations)->toBe([])
        : expect(implode("\n", $violations))->toContain('GET api/beta/closure: módulo no esencial sin module-enabled:BETA');
})->with([false, true]);

it('REQ-CORE-907 · una ruta _testing de TestingServiceProvider queda exenta; la misma firma fuera de él, no', function () {
    $probe = ModuleProbe::create()->module('Alpha');
    $register = fn (Router $r) => $r->get('api/_testing/probe-parents', fn () => 'x');

    expect(probeRouteViolations($register, $probe, [], [], ['GET api/_testing/probe-parents']))->toBe([])
        ->and(probeRouteViolations($register, $probe, [], [], []))->toHaveCount(1);
});

it('REQ-CORE-907 · una petición a una ruta de sonda con el alias provisional permission responde 403 traducido y sin dato (DEC-131)', function (string $locale, string $expected) {
    Route::middleware(['permission:probe.thing.ver:organizacion'])->get('/probe-denied-permission', function () {
        return response()->json(['data' => 'secreto', 'ran' => true]);
    });
    app()->setLocale($locale);

    $response = $this->getJson('/probe-denied-permission');

    $response->assertForbidden()->assertExactJson(['message' => $expected]);
    expect($response->getContent())->not->toContain('secreto');
})->with([
    ['es', 'No tienes permiso para realizar esta acción.'],
    ['en', 'You do not have permission to perform this action.'],
    ['pt_PT', 'Não é permitido realizar esta ação.'],
]);

it('REQ-CORE-907 · una petición a una ruta de sonda con el alias provisional module-enabled responde 403 traducido y sin dato (DEC-131)', function (string $locale, string $expected) {
    Route::middleware(['module-enabled:PROBE'])->get('/probe-denied-module', function () {
        return response()->json(['data' => 'secreto']);
    });
    app()->setLocale($locale);

    $response = $this->getJson('/probe-denied-module');

    $response->assertForbidden()->assertExactJson(['message' => $expected]);
    expect($response->getContent())->not->toContain('secreto');
})->with([
    ['es', 'Este módulo no está disponible.'],
    ['en', 'This module is not available.'],
    ['pt_PT', 'Este módulo não está disponível.'],
]);

it('REQ-CORE-907 · con ambos alias el permiso se deniega antes de ejecutar nada de la ruta', function () {
    $ran = false;
    Route::middleware(['module-enabled:PROBE', 'permission:probe.thing.ver'])->get('/probe-denied-both', function () use (&$ran) {
        $ran = true;

        return 'x';
    });

    $this->getJson('/probe-denied-both')->assertForbidden();

    expect($ran)->toBeFalse();
});

it('REQ-CORE-907 · el dorado ZFIX (módulo no esencial) es un módulo más: una ruta suya sin permission:, con el orden invertido o sin module-enabled: pone la regla en rojo', function (string $case, string $expected) {
    $sets = ModuleSet::project();
    [$essential, $codes] = ModuleRules::registryMaps(app(ModuleRegistry::class), $sets);
    $controller = 'Tests\\Fixtures\\Modules\\Zfix\\Http\\ThingController';

    $register = match ($case) {
        'sin permission' => fn (Router $r) => $r->get('api/zfix/things', [$controller, 'index']),
        'orden invertido' => fn (Router $r) => $r->middleware(['permission:zfix.thing.ver', 'module-enabled:ZFIX'])->get('api/zfix/things', [$controller, 'index']),
        'sin module-enabled' => fn (Router $r) => $r->middleware(['permission:zfix.thing.ver'])->get('api/zfix/things', [$controller, 'index']),
        'correcta' => fn (Router $r) => $r->middleware(['module-enabled:ZFIX', 'permission:zfix.thing.ver'])->get('api/zfix/things', [$controller, 'index']),
    };
    $router = new Router(app('events'), app());
    $register($router);

    $violations = ModuleRules::routes($router->getRoutes()->getRoutes(), $sets, $essential, $codes, []);

    expect($essential)->toHaveKey('Tests\\Fixtures\\Modules\\Zfix', false);
    $expected === '' ? expect($violations)->toBe([]) : expect(implode("\n", $violations))->toContain($expected);
})->with([
    ['sin permission', 'sin permission:'],
    ['orden invertido', 'module-enabled va después de permission'],
    ['sin module-enabled', 'módulo no esencial sin module-enabled:ZFIX'],
    ['correcta', ''],
]);
