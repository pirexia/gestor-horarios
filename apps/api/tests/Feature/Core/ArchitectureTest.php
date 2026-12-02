<?php

use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Model;

// Paso 0.7 · Reglas de código del aislamiento (ADR-002 §5 y T-17). Spec §11.2, bajo REQ-CORE-002.
//
// HUECO DE LA SPEC: T-17 no tiene REQ propio en la spec (ver informe del tramo 2); se cubre aquí bajo REQ-CORE-002.
// Alcance del 0.7: `app/Modules/**`, los modelos de sonda y los módulos de prueba (`tests/Fixtures/Modules`).

/** @return list<string> */
function phpFilesUnder(string ...$directories): array
{
    $files = [];
    foreach ($directories as $directory) {
        if (! is_dir($directory)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }
    sort($files);

    return $files;
}

/** Cada fichero del conjunto que contenga el patrón (rutas relativas). @return list<string> */
function filesMatching(array $files, string $pattern): array
{
    return array_values(array_map(
        fn (string $f) => str_replace(base_path().'/', '', $f),
        array_filter($files, fn (string $f) => preg_match($pattern, (string) file_get_contents($f)) === 1),
    ));
}

/** Rutas de código de módulo cubiertas por la regla (el 0.10 amplía la lista con el generador). */
function moduleCodeFiles(): array
{
    return phpFilesUnder(base_path('app/Modules'), base_path('tests/Fixtures/Modules'));
}

it('REQ-CORE-002 · todo modelo de organización extiende el modelo base (T-17)', function () {
    $models = [];
    foreach (phpFilesUnder(base_path('app/Modules'), base_path('tests/Fixtures/Modules'), base_path('tests/Fixtures/Models')) as $file) {
        $source = (string) file_get_contents($file);
        if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) && preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $source, $cls)) {
            $class = $ns[1].'\\'.$cls[1];
            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                $models[] = $class;
            }
        }
    }

    expect($models)->not->toBe([]);   // no es un verde vacío: las sondas existen
    foreach ($models as $model) {
        expect(is_subclass_of($model, OrganizationModel::class))->toBeTrue("{$model} debe extender OrganizationModel");
    }
});

it('REQ-CORE-002 · withoutGlobalScope(s) y la conexión pgsql_platform no aparecen en el código de módulos (T-17)', function () {
    expect(filesMatching(moduleCodeFiles(), '/withoutGlobalScopes?\s*\(/'))->toBe([])
        ->and(filesMatching(moduleCodeFiles(), '/pgsql_platform/'))->toBe([]);
});

it('REQ-CORE-002 · el detector de T-17 detecta un uso prohibido (control del propio test)', function () {
    $dir = sys_get_temp_dir().'/t17-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/Malo.php', '<?php Model::query()->withoutGlobalScope(OrganizationScope::class);');
    file_put_contents($dir.'/Malo2.php', "<?php DB::connection('pgsql_platform');");

    try {
        $files = phpFilesUnder($dir);
        expect(filesMatching($files, '/withoutGlobalScopes?\s*\(/'))->toHaveCount(1)
            ->and(filesMatching($files, '/pgsql_platform/'))->toHaveCount(1);
    } finally {
        array_map('unlink', glob($dir.'/*.php'));
        rmdir($dir);
    }
});
