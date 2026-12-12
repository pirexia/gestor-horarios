<?php

use App\Support\Modules\ModuleLoader;
use App\Support\Modules\ModuleRegistry;
use Tests\Fixtures\Modules\Zfix\Infrastructure\ZfixServiceProvider;

// Módulo ZFIX · REQ-CORE-901 (proveedor descubrible y registro), REQ-CORE-902 (descriptor) y REQ-CORE-903 (idioma).
// Generado por `make:module` (stubs v1, spec 0.10).

/** Fichero del proveedor del módulo: de él salen la raíz de módulos y el directorio de idioma. */
function zfixProviderFile(): string
{
    return (string) (new ReflectionClass(ZfixServiceProvider::class))->getFileName();
}

it('REQ-CORE-901 · el proveedor de ZFIX es descubrible en Infrastructure', function () {
    $root = dirname(zfixProviderFile(), 3);

    expect(ModuleLoader::discover($root, 'Tests\\Fixtures\\Modules'))->toContain(ZfixServiceProvider::class);
});

it('REQ-CORE-901 · REQ-CORE-902 · el proveedor está registrado y el registro contiene el descriptor con los valores del generador', function () {
    $descriptor = app(ModuleRegistry::class)->all()['ZFIX'] ?? null;

    expect(app()->getProvider(ZfixServiceProvider::class))->toBeInstanceOf(ZfixServiceProvider::class)
        ->and($descriptor)->not->toBeNull()
        ->and($descriptor->code())->toBe('ZFIX')
        ->and($descriptor->nameKey())->toBe('zfix.name')
        ->and($descriptor->phase())->toBe(0)
        ->and($descriptor->dependsOn())->toBe([])
        ->and($descriptor->essential())->toBe(false);
});

it('REQ-CORE-901 · las migraciones del módulo se cargan desde Database/migrations', function () {
    $path = dirname(zfixProviderFile(), 2).'/Database/migrations';

    expect(app('migrator')->paths())->toContain($path);
});

it('REQ-CORE-903 · el módulo tiene su fichero de idioma en cada idioma del registro, con el nombre no vacío', function () {
    foreach (config('locales.languages') as $directory) {
        $file = dirname(zfixProviderFile(), 4).'/lang'.'/'.$directory.'/zfix.php';

        expect($file)->toBeFile()
            ->and(trim((string) (require $file)['name']))->not->toBe('');
    }
});

it('REQ-CORE-903 · el name_key del descriptor se traduce en todos los idiomas del registro', function () {
    $nameKey = app(ModuleRegistry::class)->all()['ZFIX']->nameKey();

    foreach (config('locales.languages') as $directory) {
        expect(trans($nameKey, [], $directory))->not->toBe($nameKey);
    }
});
