<?php

use App\Support\Modules\ModuleLoader;
use Tests\Fixtures\Modules\Demo\Infrastructure\DemoServiceProvider;
use Tests\Fixtures\Modules\Zfix\Infrastructure\ZfixServiceProvider;

$fixtures = __DIR__.'/../Fixtures/Modules';

it('descubre el proveedor de un módulo en Infrastructure', function () use ($fixtures) {
    expect(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'))
        ->toContain(DemoServiceProvider::class);
});

it('REQ-CORE-901 · ignora clases que no extienden ServiceProvider: descubre exactamente Demo y el dorado Zfix (DEC-148 d)', function () use ($fixtures) {
    expect(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'))
        ->toBe([DemoServiceProvider::class, ZfixServiceProvider::class]);
});

it('REQ-CORE-901 · ModuleLoader::providers() solo mira app/Modules: el dorado no se descubre en la aplicación', function () {
    expect(ModuleLoader::providers(dirname(__DIR__, 2)))->not->toContain(ZfixServiceProvider::class);
});

it('devuelve una lista vacía si el directorio no existe o no tiene módulos', function () {
    expect(ModuleLoader::discover(__DIR__.'/no-existe', 'App\\Modules'))->toBe([]);
});

it('es determinista: el orden no depende del sistema de ficheros', function () use ($fixtures) {
    expect(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'))
        ->toBe(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'));
});
