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
        expect((new $model)->getHidden())->toContain('id', 'organization_id');   // sec#6: nunca se serializan
    }
});

/**
 * Código de la aplicación sometido a T-17: TODO `app/` salvo `app/Support` (el núcleo, que implementa el aislamiento) y los
 * módulos de prueba. Lista cerrada de excepciones por fichero y construcción (T17_ALLOWLIST).
 *
 * @return list<string>
 */
function t17Files(): array
{
    $files = array_filter(
        phpFilesUnder(base_path('app'), base_path('tests/Fixtures/Modules')),
        fn (string $file) => ! str_starts_with($file, base_path('app/Support').'/'),
    );

    return array_values($files);
}

/**
 * Excepciones aprobadas: fichero => construcciones permitidas SOLO ahí. Lista cerrada; ampliarla exige aprobación.
 * `HealthController`: endpoint de plataforma sin datos de negocio (`select 1`, D-34, excepción explícita a INV-002).
 */
const T17_ALLOWLIST = [
    'app/Http/Controllers/HealthController.php' => ['DB::table/select/statement/unprepared/raw/insert/update/delete'],
];

/** Construcciones que se saltan el scope o la conexión de aplicación (T-17, sec#4): cada una con su nombre. */
const T17_FORBIDDEN = [
    'withoutGlobalScope(s)' => '/withoutGlobalScopes?\s*\(/',
    'newQueryWithoutScope(s)' => '/newQueryWithoutScopes?\s*\(/',
    'newQueryWithoutRelationships' => '/newQueryWithoutRelationships\s*\(/',
    'DB::table/select/statement/unprepared/raw/insert/update/delete' => '/\bDB::(table|select|selectOne|selectResultSets|cursor|scalar|statement|unprepared|raw|insert|update|delete|affectingStatement|connection|unprepared)\s*\(/',
    'consulta cruda (*Raw)' => '/->\s*(where|orWhere|select|orderBy|having|groupBy|from|join)Raw\s*\(/i',
    'conexión pgsql_platform o pgsql_owner' => '/pgsql_(platform|owner)/',
];

/** @return array<string, list<string>> construcción prohibida => ficheros que la contienen */
function t17Violations(array $files): array
{
    $result = [];
    foreach (T17_FORBIDDEN as $name => $pattern) {
        $result[$name] = array_values(array_filter(
            filesMatching($files, $pattern),
            fn (string $file) => ! in_array($name, T17_ALLOWLIST[$file] ?? [], true),
        ));
    }

    return $result;
}

it('REQ-CORE-002 · el código de la aplicación fuera de app/Support no se salta el scope ni la conexión (T-17, lista blanca explícita)', function () {
    $files = array_map(fn (string $f) => str_replace(base_path().'/', '', $f), t17Files());
    expect($files)->toContain('app/Providers/AppServiceProvider.php')                     // el alcance es todo app/, no solo Modules
        ->and($files)->not->toContain('app/Support/Organization/OrganizationScope.php');   // y app/Support queda fuera

    expect(array_filter(t17Violations(t17Files())))->toBe([])
        ->and(array_keys(T17_ALLOWLIST))->toBe(['app/Http/Controllers/HealthController.php']);
});

it('REQ-CORE-002 · el detector de T-17 detecta cada uso prohibido (control del propio test)', function (string $name, string $code) {
    $dir = sys_get_temp_dir().'/t17-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/Malo.php', '<?php '.$code);

    try {
        expect(t17Violations(phpFilesUnder($dir))[$name])->toHaveCount(1);
    } finally {
        array_map('unlink', glob($dir.'/*.php'));
        rmdir($dir);
    }
})->with([
    ['withoutGlobalScope(s)', 'Model::query()->withoutGlobalScope(OrganizationScope::class);'],
    ['withoutGlobalScope(s)', 'Model::withoutGlobalScopes()->get();'],
    ['newQueryWithoutScope(s)', '$m->newQueryWithoutScopes();'],
    ['newQueryWithoutScope(s)', '$m->newQueryWithoutScope(X::class);'],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::table('t')->get();"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::select('select 1');"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::statement('x');"],
    ['DB::table/select/statement/unprepared/raw/insert/update/delete', "DB::unprepared('x');"],
    ['consulta cruda (*Raw)', "\$q->whereRaw('1=1');"],
    ['consulta cruda (*Raw)', "\$q->selectRaw('1');"],
    ['conexión pgsql_platform o pgsql_owner', "DB::connection('pgsql_platform');"],
    ['conexión pgsql_platform o pgsql_owner', "config('database.connections.pgsql_owner');"],
]);

it('REQ-CORE-050 · nada de app/ referencia clases de tests (Tests\\): lo de la suite lo registra la propia suite', function () {
    $appFiles = phpFilesUnder(base_path('app'), base_path('bootstrap'), base_path('config'), base_path('routes'));
    // routes/testing.php es del paquete de pruebas: lo carga el proveedor de tests, no la aplicación.
    $appFiles = array_values(array_filter($appFiles, fn (string $f) => ! str_ends_with($f, 'routes/testing.php')));

    expect($appFiles)->not->toBe([])
        ->and(filesMatching($appFiles, '/(?<![\w$])Tests\\\\[A-Za-z]/'))->toBe([]);

    $dir = sys_get_temp_dir().'/t17-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/Malo.php', '<?php use Tests\Fixtures\Foo;');
    try {
        expect(filesMatching(phpFilesUnder($dir), '/(?<![\w$])Tests\\\\[A-Za-z]/'))->toHaveCount(1);   // control positivo
    } finally {
        unlink($dir.'/Malo.php');
        rmdir($dir);
    }
});
