<?php

use App\Support\Modules\Generator\ModuleInventory;
use App\Support\Modules\ModuleLoader;
use App\Support\Modules\ModuleRegistry;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\GeneratorSandbox;

// Paso 0.10 · REQ-CORE-900, 901 y 903 · `make:module`: validación antes de escribir, nunca sobrescribe, solo local y testing, y lo
// que genera (proveedor descubrible, descriptor, rutas, idiomas del registro). Todo se escribe en un directorio temporal bajo
// tests/Fixtures/_generated/ que se borra al terminar: nada toca `app/Modules` (spec §11.1).

afterEach(function () {
    GeneratorSandbox::removeAll();
    $this->app['env'] = 'testing';
});

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function moduleArguments(GeneratorSandbox $sandbox, array $extra = []): array
{
    return array_merge(['code' => 'WIDGETS', '--name' => 'Módulo ficticio de pruebas', '--phase' => 2], $sandbox->destination(), $extra);
}

/** @return array<string, mixed> */
function entityArguments(): array
{
    return ['--entity' => 'Widget', '--table' => 'widgets_items', '--alias' => 'widgets_item', '--timestamp' => '2026_12_12_000200'];
}

/** @param  array<string, mixed>  $arguments */
function runMakeModule(array $arguments): array
{
    $exit = Artisan::call('make:module', $arguments);

    return [$exit, Artisan::output()];
}

it('REQ-CORE-900 · cada entrada inválida termina con código distinto de cero, un mensaje traducido y ningún fichero nuevo ni modificado', function (array $override, string $key, array $replace) {
    $sandbox = GeneratorSandbox::create();
    $before = GeneratorSandbox::treeFingerprint();

    [$exit, $output] = runMakeModule(moduleArguments($sandbox, array_filter(array_replace(entityArguments(), $override), fn (mixed $value) => $value !== null)));

    expect($exit)->not->toBe(0)
        ->and($output)->toContain(__($key, $replace))
        ->and(GeneratorSandbox::treeFingerprint())->toBe($before)
        ->and($sandbox->files())->toBe([]);
})->with([
    'código en minúsculas' => [['code' => 'widgets'], 'make_module.errors.code_format', ['code' => 'widgets']],
    'código con dígitos' => [['code' => 'WIDG3TS'], 'make_module.errors.code_format', ['code' => 'WIDG3TS']],
    'código de más de 8 letras' => [['code' => 'WIDGETSXX'], 'make_module.errors.code_format', ['code' => 'WIDGETSXX']],
    'código de una letra' => [['code' => 'W'], 'make_module.errors.code_format', ['code' => 'W']],
    'código ya registrado' => [['code' => 'ZFIX', '--table' => 'otra_tabla', '--alias' => 'otro_alias'], 'make_module.errors.code_exists', ['code' => 'ZFIX']],
    'dependencia inexistente' => [['--depends-on' => 'NOEXISTE'], 'make_module.errors.dependency_unknown', ['code' => 'NOEXISTE']],
    'dependencia con formato inválido' => [['--depends-on' => 'mal'], 'make_module.errors.dependency_format', ['code' => 'mal']],
    'ciclo: depende de sí mismo' => [['--depends-on' => 'WIDGETS'], 'make_module.errors.dependency_cycle', []],
    'esencial que depende de un no esencial' => [['--essential' => true, '--depends-on' => 'ZFIX'], 'make_module.errors.essential_dependency', ['code' => 'ZFIX']],
    'tabla que ya existe en el catálogo' => [['--table' => 'users'], 'make_module.errors.table_exists', ['table' => 'users']],
    'tabla compartida' => [['--table' => 'organizations'], 'make_module.errors.table_exists', ['table' => 'organizations']],
    'tabla de otro módulo (el dorado)' => [['--table' => 'zfix_things'], 'make_module.errors.table_exists', ['table' => 'zfix_things']],
    'tabla con formato inválido' => [['--table' => 'Mala-Tabla'], 'make_module.errors.table_format', ['table' => 'Mala-Tabla']],
    'alias repetido' => [['--alias' => 'zfix_thing'], 'make_module.errors.alias_exists', ['alias' => 'zfix_thing']],
    'alias del núcleo repetido' => [['--alias' => 'organization'], 'make_module.errors.alias_exists', ['alias' => 'organization']],
    'alias con formato inválido' => [['--alias' => 'Alias-Malo'], 'make_module.errors.alias_format', ['alias' => 'Alias-Malo']],
    'entidad en minúsculas' => [['--entity' => 'widget'], 'make_module.errors.entity_format', ['entity' => 'widget']],
    'entidad sin tabla ni alias' => [['--table' => null, '--alias' => null], 'make_module.errors.entity_options', []],
    'timestamp mal formado' => [['--timestamp' => '2026-12-12'], 'make_module.errors.timestamp_invalid', ['timestamp' => '2026-12-12']],
    'timestamp con fecha inexistente' => [['--timestamp' => '2026_02_30_000000'], 'make_module.errors.timestamp_invalid', ['timestamp' => '2026_02_30_000000']],
    'timestamp con hora inexistente' => [['--timestamp' => '2026_02_20_250000'], 'make_module.errors.timestamp_invalid', ['timestamp' => '2026_02_20_250000']],
    'fase no numérica' => [['--phase' => 'x'], 'make_module.errors.phase_invalid', []],
    'sin nombre' => [['--name' => ''], 'make_module.errors.name_required', []],
    'destino --path fuera de tests/Fixtures' => [['--path' => 'app/Otros', '--namespace' => 'App\\Modules'], 'make_module.errors.destination_forbidden', ['option' => 'path', 'value' => 'app/Otros']],
    'destino --path que escapa con ..' => [['--path' => 'tests/Fixtures/../../app/Modules'], 'make_module.errors.destination_forbidden', ['option' => 'path', 'value' => 'tests/Fixtures/../../app/Modules']],
    'destino --lang-path fuera de tests/Fixtures' => [['--lang-path' => 'lang/otros'], 'make_module.errors.destination_forbidden', ['option' => 'lang-path', 'value' => 'lang/otros']],
    'destino --tests-path fuera de tests/Fixtures' => [['--tests-path' => 'tests/Unit'], 'make_module.errors.destination_forbidden', ['option' => 'tests-path', 'value' => 'tests/Unit']],
    'destino mixto: --path por defecto con lang y tests de fixtures' => [['--path' => 'app/Modules', '--namespace' => 'App\\Modules'], 'make_module.errors.destination_mixed', []],
    'destino mixto: --lang-path por defecto con el resto de fixtures' => [['--lang-path' => 'lang'], 'make_module.errors.destination_mixed', []],
    'destino mixto: --tests-path por defecto con el resto de fixtures' => [['--tests-path' => 'tests/Feature'], 'make_module.errors.destination_mixed', []],
    'espacio de nombres ajeno' => [['--namespace' => 'Otro\\Espacio'], 'make_module.errors.namespace_forbidden', ['value' => 'Otro\\Espacio']],
    'espacio de nombres de la aplicación con destino de fixtures' => [['--namespace' => 'App\\Modules'], 'make_module.errors.namespace_forbidden', ['value' => 'App\\Modules']],
]);

it('REQ-CORE-900 · un directorio de módulo existente se rechaza sin escribir nada', function () {
    $sandbox = GeneratorSandbox::create();
    mkdir($sandbox->absolute('Modules/Widgets'), 0775, true);
    $before = GeneratorSandbox::treeFingerprint();

    [$exit, $output] = runMakeModule(moduleArguments($sandbox));

    expect($exit)->not->toBe(0)
        ->and($output)->toContain(__('make_module.errors.directory_exists', ['path' => $sandbox->relative.'/Modules/Widgets']))
        ->and(GeneratorSandbox::treeFingerprint())->toBe($before)
        ->and($sandbox->files())->toBe([]);
});

it('REQ-CORE-900 · nunca sobrescribe: un fichero de idioma existente corta la generación sin escribir ni tocar nada', function () {
    $sandbox = GeneratorSandbox::create();
    mkdir($sandbox->absolute('lang/es'), 0775, true);
    file_put_contents($sandbox->absolute('lang/es/widgets.php'), "<?php\n\nreturn ['name' => 'Original'];\n");

    [$exit, $output] = runMakeModule(moduleArguments($sandbox));

    expect($exit)->not->toBe(0)
        ->and($output)->toContain(__('make_module.errors.file_exists', ['path' => $sandbox->relative.'/lang/es/widgets.php']))
        ->and($sandbox->files())->toBe(['lang/es/widgets.php'])
        ->and(file_get_contents($sandbox->absolute('lang/es/widgets.php')))->toContain('Original');
});

it('REQ-CORE-900 · nunca sobrescribe: generar dos veces el mismo módulo falla la segunda sin cambiar ningún fichero', function () {
    $sandbox = GeneratorSandbox::create();
    [$first] = runMakeModule(moduleArguments($sandbox, entityArguments()));
    $written = $sandbox->files();
    $hashes = array_map(fn (string $file) => md5_file($sandbox->absolute($file)), $written);

    [$second, $output] = runMakeModule(moduleArguments($sandbox, entityArguments()));

    expect($first)->toBe(0)
        ->and($second)->not->toBe(0)
        ->and($output)->toContain(__('make_module.errors.directory_exists', ['path' => $sandbox->relative.'/Modules/Widgets']))
        ->and($sandbox->files())->toBe($written)
        ->and(array_map(fn (string $file) => md5_file($sandbox->absolute($file)), $written))->toBe($hashes);
});

it('REQ-CORE-900 · fuera de local y testing (production, staging) termina con código distinto de cero sin escribir nada', function (string $environment) {
    $sandbox = GeneratorSandbox::create();
    $before = GeneratorSandbox::treeFingerprint();
    $this->app['env'] = $environment;

    [$exit, $output] = runMakeModule(moduleArguments($sandbox, entityArguments()));

    expect($exit)->not->toBe(0)
        ->and($output)->toContain(__('make_module.environment_forbidden', ['env' => $environment]))
        ->and(GeneratorSandbox::treeFingerprint())->toBe($before)
        ->and($sandbox->files())->toBe([]);
})->with(['production', 'staging']);

it('REQ-CORE-900 · en el entorno local también funciona', function () {
    $sandbox = GeneratorSandbox::create();
    $this->app['env'] = 'local';

    [$exit] = runMakeModule(moduleArguments($sandbox));

    expect($exit)->toBe(0)->and($sandbox->files())->not->toBe([]);
});

it('REQ-CORE-900 · con --dry-run lista los ficheros de §5.2 sin escribir ninguno, y la salida real escribe exactamente esos', function () {
    $sandbox = GeneratorSandbox::create();
    $before = GeneratorSandbox::treeFingerprint();

    [$exit, $output] = runMakeModule(moduleArguments($sandbox, entityArguments() + ['--dry-run' => true]));

    expect($exit)->toBe(0)
        ->and($output)->toContain(__('make_module.dry_run', ['count' => 10]))
        ->and(GeneratorSandbox::treeFingerprint())->toBe($before)
        ->and($sandbox->files())->toBe([]);

    $listed = array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line) => str_starts_with($line, $sandbox->relative)));
    [$real] = runMakeModule(moduleArguments($sandbox, entityArguments()));

    expect($real)->toBe(0)
        ->and(array_map(fn (string $file) => $sandbox->relative.'/'.$file, $sandbox->files()))->toEqualCanonicalizing($listed);
});

it('REQ-CORE-900 · escribe exactamente los ficheros de §5.2: los de entidad solo con --entity', function () {
    $sandbox = GeneratorSandbox::create();

    [$exit] = runMakeModule(moduleArguments($sandbox));
    $withoutEntity = $sandbox->files();

    expect($exit)->toBe(0)
        ->and($withoutEntity)->toBe([
            'Modules/Widgets/Http/routes.php',
            'Modules/Widgets/Infrastructure/WidgetsDescriptor.php',
            'Modules/Widgets/Infrastructure/WidgetsServiceProvider.php',
            'lang/en/widgets.php',
            'lang/es/widgets.php',
            'lang/pt_PT/widgets.php',
            'tests/Widgets/WidgetsModuleTest.php',
        ]);   // sin Domain/ ni Database/ ni test de aislamiento (una capa no se crea hasta que tiene contenido)

    $other = GeneratorSandbox::create();
    [$exit] = runMakeModule(moduleArguments($other, entityArguments()));

    expect($exit)->toBe(0)
        ->and($other->files())->toBe([
            'Modules/Widgets/Database/migrations/2026_12_12_000200_create_widgets_items_table.php',
            'Modules/Widgets/Domain/Models/Widget.php',
            'Modules/Widgets/Http/routes.php',
            'Modules/Widgets/Infrastructure/WidgetsDescriptor.php',
            'Modules/Widgets/Infrastructure/WidgetsServiceProvider.php',
            'lang/en/widgets.php',
            'lang/es/widgets.php',
            'lang/pt_PT/widgets.php',
            'tests/Widgets/WidgetIsolationTest.php',
            'tests/Widgets/WidgetsModuleTest.php',
        ]);
});

it('REQ-CORE-900 · sin --timestamp el prefijo de la migración sale del reloj en UTC; con él, es el indicado (DEC-146)', function () {
    $this->travelTo(new DateTimeImmutable('2027-03-04 06:07:08', new DateTimeZone('Europe/Madrid')));   // 05:07:08 UTC
    $sandbox = GeneratorSandbox::create();

    runMakeModule(moduleArguments($sandbox, array_diff_key(entityArguments(), ['--timestamp' => 1])));

    expect($sandbox->files())->toContain('Modules/Widgets/Database/migrations/2027_03_04_050708_create_widgets_items_table.php');

    $fixed = GeneratorSandbox::create();
    runMakeModule(moduleArguments($fixed, ['code' => 'GADGETS'] + array_replace(entityArguments(), ['--table' => 'gadgets_items', '--alias' => 'gadgets_item'])));

    expect($fixed->files())->toContain('Modules/Gadgets/Database/migrations/2026_12_12_000200_create_gadgets_items_table.php');
});

it('REQ-CORE-900 · si existe bootstrap/cache/modules.php avisa de que el módulo no se descubrirá hasta modules:clear', function () {
    $sandbox = GeneratorSandbox::create();
    $original = $this->app->bootstrapPath();
    mkdir($sandbox->absolute('bootstrap/cache'), 0775, true);
    file_put_contents($sandbox->absolute('bootstrap/cache/modules.php'), "<?php return [];\n");
    $this->app->useBootstrapPath($sandbox->absolute('bootstrap'));

    try {
        [$exit, $output] = runMakeModule(moduleArguments($sandbox));
    } finally {
        $this->app->useBootstrapPath($original);
    }

    expect($exit)->toBe(0)->and($output)->toContain(__('make_module.cache_warning'));
});

it('REQ-CORE-900 · INV-009 · los mensajes salen traducidos en es, en y pt_PT', function () {
    $messages = [];
    foreach (['es', 'en', 'pt_PT'] as $locale) {
        $this->app->setLocale($locale);
        $sandbox = GeneratorSandbox::create();
        [, $output] = runMakeModule(moduleArguments($sandbox, ['code' => 'malo']));
        $messages[$locale] = $output;

        expect($output)->toContain(__('make_module.errors.code_format', ['code' => 'malo'], $locale));
    }

    expect(array_unique($messages))->toHaveCount(3);
});

it('REQ-CORE-903 · un fichero de idioma por cada idioma del registro con el nombre recibido, y nada en lang/ de la aplicación', function () {
    $sandbox = GeneratorSandbox::create();
    $langBefore = array_filter(GeneratorSandbox::treeFingerprint(), fn (string $file) => str_starts_with($file, 'lang/'), ARRAY_FILTER_USE_KEY);

    runMakeModule(moduleArguments($sandbox, ['--name' => "Módulo con 'comillas' y \\ barra"]));

    $langAfter = array_filter(GeneratorSandbox::treeFingerprint(), fn (string $file) => str_starts_with($file, 'lang/'), ARRAY_FILTER_USE_KEY);
    expect($langAfter)->toBe($langBefore);

    foreach (config('locales.languages') as $directory) {
        $file = $sandbox->absolute('lang/'.$directory.'/widgets.php');

        expect($file)->toBeFile()
            ->and((require $file)['name'])->toBe("Módulo con 'comillas' y \\ barra");
    }
});

it('REQ-CORE-903 · con un idioma de sonda en el registro el generador crea también su fichero (sin lista fija)', function () {
    config()->set('locales.languages', [...config('locales.languages'), 'fr' => 'fr', 'de' => 'de']);
    $sandbox = GeneratorSandbox::create();

    runMakeModule(moduleArguments($sandbox));

    expect($sandbox->files())->toContain('lang/fr/widgets.php', 'lang/de/widgets.php', 'lang/es/widgets.php', 'lang/en/widgets.php', 'lang/pt_PT/widgets.php');
});

it('REQ-CORE-901 · REQ-CORE-902 · el módulo generado es descubrible y registra su descriptor con los valores pasados al generador', function () {
    $sandbox = GeneratorSandbox::create();
    runMakeModule(moduleArguments($sandbox, entityArguments() + ['--depends-on' => 'ZFIX']));

    /** @var ClassLoader $loader */
    $loader = require base_path('vendor/autoload.php');
    $loader->addPsr4('Tests\\Fixtures\\Modules\\Widgets\\', $sandbox->absolute('Modules/Widgets'), true);
    $provider = 'Tests\\Fixtures\\Modules\\Widgets\\Infrastructure\\WidgetsServiceProvider';

    expect(ModuleLoader::discover($sandbox->absolute('Modules'), 'Tests\\Fixtures\\Modules'))->toBe([$provider]);

    // Un registro propio: no se contamina el de la aplicación (el proveedor real registraría también su alias de auditoría).
    $original = app(ModuleRegistry::class);
    $fresh = new ModuleRegistry;
    $this->app->instance(ModuleRegistry::class, $fresh);
    try {
        (new $provider($this->app))->register();
    } finally {
        $this->app->instance(ModuleRegistry::class, $original);
    }

    $descriptor = $fresh->all()['WIDGETS'];
    expect($descriptor->code())->toBe('WIDGETS')
        ->and($descriptor->nameKey())->toBe('widgets.name')
        ->and($descriptor->phase())->toBe(2)
        ->and($descriptor->dependsOn())->toBe(['ZFIX'])
        ->and($descriptor->essential())->toBeFalse()
        ->and($descriptor->declaredPermissions())->toBe([]);
});

it('REQ-CORE-901 · un módulo esencial lleva rutas sin module-enabled, y uno no esencial lo lleva delante', function () {
    $essential = GeneratorSandbox::create();
    $optional = GeneratorSandbox::create();
    runMakeModule(moduleArguments($essential, ['--essential' => true]));
    runMakeModule(moduleArguments($optional));

    expect(file_get_contents($essential->absolute('Modules/Widgets/Http/routes.php')))->not->toContain("'module-enabled:WIDGETS'")
        ->and(file_get_contents($optional->absolute('Modules/Widgets/Http/routes.php')))->toContain("'module-enabled:WIDGETS'");
});

it('REQ-CORE-900 · el inventario real conoce los módulos, las tablas del catálogo y las compartidas, y los alias de auditoría', function () {
    $inventory = app(ModuleInventory::class);

    expect(array_keys($inventory->modules()))->toBe(['ZFIX'])
        ->and($inventory->tables())->toContain('users', 'organizations', 'zfix_things', 'audit_logs')
        ->and($inventory->aliases())->toContain('organization', 'zfix_thing');
});
