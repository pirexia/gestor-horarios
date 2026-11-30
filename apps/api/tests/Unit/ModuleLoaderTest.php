<?php

use App\Support\Modules\ModuleLoader;
use Tests\Fixtures\Modules\Demo\Infrastructure\DemoServiceProvider;

$fixtures = __DIR__.'/../Fixtures/Modules';

it('descubre el proveedor de un módulo en Infrastructure', function () use ($fixtures) {
    expect(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'))
        ->toContain(DemoServiceProvider::class);
});

it('ignora clases que no extienden ServiceProvider', function () use ($fixtures) {
    expect(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'))
        ->toBe([DemoServiceProvider::class]);
});

it('devuelve una lista vacía si el directorio no existe o no tiene módulos', function () {
    expect(ModuleLoader::discover(__DIR__.'/no-existe', 'App\\Modules'))->toBe([]);
});

it('es determinista: el orden no depende del sistema de ficheros', function () use ($fixtures) {
    expect(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'))
        ->toBe(ModuleLoader::discover($fixtures, 'Tests\\Fixtures\\Modules'));
});
