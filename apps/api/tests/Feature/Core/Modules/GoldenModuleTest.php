<?php

use App\Support\Audit\AuditRegistry;
use App\Support\Modules\Generator\ModuleInventory;
use App\Support\Modules\Generator\RegisteredModuleInventory;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\GeneratorSandbox;
use Tests\Support\InventoryWithout;

// Paso 0.10 · REQ-CORE-911 · La salida del generador es código válido del proyecto: el *fixture* dorado ZFIX (DEC-144) se
// regenera con los mismos argumentos y sale IDÉNTICO byte a byte. Cambiar un *stub* sin regenerar el dorado pone este test en
// rojo. La regeneración va a un directorio temporal bajo tests/Fixtures/_generated/ (nunca a `app/Modules`).

afterEach(fn () => GeneratorSandbox::removeAll());

/** Argumentos con los que se genera y se regenera el dorado (DEC-144, DEC-146, DEC-148): el `--timestamp` queda aquí escrito. */
const GOLDEN_ARGUMENTS = [
    'code' => 'ZFIX',
    '--name' => 'Módulo ficticio',
    '--phase' => 0,
    '--entity' => 'FixtureThing',
    '--table' => 'zfix_things',
    '--alias' => 'zfix_thing',
    '--timestamp' => '2026_12_12_000100',
];

/** El generador rechazaría ZFIX por duplicado (ya está registrado en la suite): se regenera con un inventario sin él. */
function bindInventoryWithoutGolden(): void
{
    app()->bind(ModuleInventory::class, fn ($app) => new InventoryWithout(
        new RegisteredModuleInventory($app->make(ModuleRegistry::class), $app->make(AuditRegistry::class), $app->make('config'), $app->basePath()),
        'ZFIX', 'zfix_things', 'zfix_thing',
    ));
}

/**
 * Ficheros commiteados del dorado por su ruta equivalente en el directorio temporal (`Modules/`, `lang/`, `tests/`).
 *
 * @return array<string, string> ruta en el directorio temporal => ruta commiteada (relativa a apps/api)
 */
function goldenFiles(): array
{
    $files = [];
    foreach (phpFilesUnder(base_path('tests/Fixtures/Modules/Zfix')) as $file) {
        $files['Modules/Zfix/'.substr($file, strlen(base_path('tests/Fixtures/Modules/Zfix/')))] = $file;
    }
    foreach (array_values(config('locales.languages')) as $directory) {
        $files['lang/'.$directory.'/zfix.php'] = base_path('tests/Fixtures/lang/'.$directory.'/zfix.php');
    }
    foreach (phpFilesUnder(base_path('tests/Feature/Zfix')) as $file) {
        $files['tests/Zfix/'.basename($file)] = $file;
    }
    ksort($files);

    return $files;
}

it('REQ-CORE-911 · regenerar el dorado con los mismos argumentos sale idéntico byte a byte, sin excluir ningún fichero', function () {
    bindInventoryWithoutGolden();
    $sandbox = GeneratorSandbox::create();

    $exit = Artisan::call('make:module', GOLDEN_ARGUMENTS + $sandbox->destination());

    $golden = goldenFiles();
    expect($exit)->toBe(0)
        ->and($sandbox->files())->toBe(array_keys($golden))
        ->and(count($golden))->toBe(10);

    foreach ($golden as $regenerated => $committed) {
        expect(file_get_contents($sandbox->absolute($regenerated)))->toBe(file_get_contents($committed), $regenerated);
    }
});

it('REQ-CORE-911 · el nombre de la migración del dorado sale de --timestamp y no del reloj (regenerar otro día no lo cambia)', function () {
    $migrations = glob(base_path('tests/Fixtures/Modules/Zfix/Database/migrations/*.php'));

    expect($migrations)->toBe([base_path('tests/Fixtures/Modules/Zfix/Database/migrations/2026_12_12_000100_create_zfix_things_table.php')])
        ->and(GOLDEN_ARGUMENTS['--timestamp'])->toBe('2026_12_12_000100');
});

it('REQ-CORE-911 · sin --timestamp la regeneración NO sería idéntica: el reloj entra en el nombre (control del test)', function () {
    bindInventoryWithoutGolden();
    $this->travelTo(new DateTimeImmutable('2030-01-02 03:04:05', new DateTimeZone('UTC')));
    $sandbox = GeneratorSandbox::create();

    Artisan::call('make:module', array_diff_key(GOLDEN_ARGUMENTS, ['--timestamp' => 1]) + $sandbox->destination());

    expect($sandbox->files())->not->toBe(array_keys(goldenFiles()))
        ->and($sandbox->files())->toContain('Modules/Zfix/Database/migrations/2030_01_02_030405_create_zfix_things_table.php');
});

it('REQ-CORE-911 · el dorado se genera en tests/Fixtures y no existe nada suyo en app/ ni en lang/ de la aplicación', function () {
    expect(is_dir(base_path('app/Modules/Zfix')))->toBeFalse()
        ->and(glob(base_path('lang/*/zfix.php')))->toBe([])
        ->and(glob(base_path('tests/Fixtures/lang/*/zfix.php')))->toHaveCount(3);
});
