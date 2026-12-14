<?php

use App\Support\Modules\ModuleRegistry;
use Tests\Support\Architecture\ModuleProbe;
use Tests\Support\Architecture\ModuleRules;
use Tests\Support\Architecture\ModuleSet;
use Tests\Support\Architecture\SourceScan;

// Paso 0.10 · REQ-CORE-908 · Frontera entre módulos (INV-007, DEC-136). Usa el análisis de `arch()` de Pest sobre cada fichero.

afterEach(fn () => ModuleProbe::removeAll());

/** @return list<string> ficheros del núcleo (todo `app/` salvo `app/Modules`): no pueden usar ningún módulo */
function coreFiles(): array
{
    return array_values(array_filter(
        phpFilesUnder(base_path('app')),
        fn (string $file) => ! str_starts_with($file, base_path('app/Modules').'/'),
    ));
}

// `arch()` de Pest sobre el código real: los módulos (de fixture, hoy) no usan la capa HTTP ni los proveedores de la aplicación.
arch('REQ-CORE-908 · los módulos de fixture no usan App\Http')
    ->expect('Tests\Fixtures\Modules')
    ->not->toUse('App\Http');

arch('REQ-CORE-908 · los módulos de fixture no usan App\Providers')
    ->expect('Tests\Fixtures\Modules')
    ->not->toUse('App\Providers');

it('REQ-CORE-908 · el código real cumple la frontera: módulos entre sí, módulos hacia App\Http, App\Providers y Tests\, y el núcleo (todo app/ salvo app/Modules) hacia los módulos', function () {
    $sets = ModuleSet::project();

    expect(ModuleRules::boundary($sets, coreFiles()))->toBe([]);
});

it('REQ-CORE-908 · la lista de excepciones de la frontera está vacía (DEC-136)', function () {
    expect(ModuleRules::BOUNDARY_EXCEPTIONS)->toBe([]);
});

it('REQ-CORE-908 · no es un verde vacío: la regla ve los ficheros de los módulos de fixture y sus dependencias', function () {
    $files = phpFilesUnder(base_path('tests/Fixtures/Modules'));
    $uses = SourceScan::usesOf(base_path('tests/Fixtures/Modules/Auditoria/Models/AuditItem.php'));

    expect(count($files))->toBeGreaterThanOrEqual(5)
        ->and($uses)->toContain('App\Support\Audit\Auditable', 'App\Support\Organization\OrganizationModel')
        ->and(count(coreFiles()))->toBeGreaterThan(30)
        ->and(array_filter(coreFiles(), fn (string $file) => str_contains($file, '/app/Http/') || str_contains($file, '/app/Providers/')))->not->toBe([]);
});

it('REQ-CORE-908 · una sonda válida cumple: un módulo usa de otro solo su superficie pública (Domain salvo Domain\Models) y lo suyo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta');
    $alpha = $probe->namespaceOf('Alpha');
    $probe->usingFile('Alpha', 'Domain/Events/ThingCreated.php', [])
        ->usingFile('Alpha', 'Domain/Contracts/ThingReader.php', [])
        ->usingFile('Alpha', 'Domain/Models/Thing.php', [])
        ->usingFile('Beta', 'Application/Reacts.php', [$alpha.'\\Domain\\Events\\ThingCreated', $alpha.'\\Domain\\Contracts\\ThingReader'])
        ->usingFile('Beta', 'Application/Own.php', [$probe->namespaceOf('Beta').'\\Domain\\Models\\Mine', 'App\\Support\\Audit\\Auditable']);

    expect(ModuleRules::boundary([$probe->set()]))->toBe([]);
});

it('REQ-CORE-908 · control positivo: importar Domain\Models de otro módulo pone la regla en rojo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta');
    $probe->usingFile('Alpha', 'Domain/Models/Thing.php', [])
        ->usingFile('Beta', 'Application/Reaches.php', [$probe->namespaceOf('Alpha').'\\Domain\\Models\\Thing']);

    $violations = ModuleRules::boundary([$probe->set()]);

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('Beta/Application/Reaches.php')->toContain('fuera de la superficie pública');
});

it('REQ-CORE-908 · control positivo: importar Application, Infrastructure o Http de otro módulo, o una clase suelta de su raíz, también', function (string $internal) {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta');
    $probe->usingFile('Beta', 'Application/Reaches.php', [$probe->namespaceOf('Alpha').'\\'.$internal]);

    expect(ModuleRules::boundary([$probe->set()]))->toHaveCount(1);
})->with(['Application\\UseCase', 'Infrastructure\\AlphaRepository', 'Http\\Controllers\\ThingController', 'Secret']);

it('REQ-CORE-908 · control positivo: un módulo que usa App\Http, App\Providers o Tests\ pone la regla en rojo', function (string $forbidden) {
    $probe = ModuleProbe::create()->module('Alpha');
    $probe->usingFile('Alpha', 'Application/Reaches.php', [$forbidden]);

    $violations = ModuleRules::boundary([$probe->set()]);

    expect($violations)->toHaveCount(1)->and($violations[0])->toContain($forbidden);
})->with(['App\Http\Controllers\HealthController', 'App\Providers\AppServiceProvider', 'Tests\Support\ProbeData']);

it('REQ-CORE-908 · control positivo: el núcleo (App\Support) que importa un módulo pone la regla en rojo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->usingFile('Alpha', 'Domain/Events/ThingCreated.php', []);
    $support = $probe->directory.'/Support/Leaks.php';
    mkdir(dirname($support), 0777, true);
    file_put_contents($support, "<?php\n\nnamespace App\\Support;\n\nuse ".$probe->namespaceOf('Alpha')."\\Domain\\Events\\ThingCreated;\n\nfinal class Leaks {}\n");

    $violations = ModuleRules::boundary([$probe->set()], [$support]);

    expect($violations)->toHaveCount(1)->and($violations[0])->toContain('el núcleo no usa módulos');
});

it('REQ-CORE-908 · control positivo: un nombre totalmente cualificado en línea (sin use) en un routes.php de sonda o en un fichero del núcleo pone la regla en rojo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta');
    $alpha = $probe->namespaceOf('Alpha');
    $probe->file('Beta', 'Http/routes.php', "<?php\n\nreturn [\\{$alpha}\\Domain\\Models\\Thing::class];\n");
    $core = $probe->directory.'/Http/Leaks.php';
    mkdir(dirname($core), 0777, true);
    file_put_contents($core, "<?php\n\nnamespace App\\Http;\n\nfinal class Leaks\n{\n    public function go(): string\n    {\n        return \\{$alpha}\\Domain\\Events\\ThingCreated::class;\n    }\n}\n");

    $violations = ModuleRules::boundary([$probe->set()], [$core]);

    expect($violations)->toHaveCount(2)
        ->and(implode("\n", $violations))->toContain('Beta/Http/routes.php')->toContain('Domain\\Models\\Thing')->toContain('el núcleo no usa módulos');
});

it('REQ-CORE-908 · control positivo: también se ve en un fichero sin clase (routes.php) y en un `use` agrupado', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta');
    $alpha = $probe->namespaceOf('Alpha');
    $probe->file('Beta', 'Http/routes.php', "<?php\n\nuse {$alpha}\\Http\\ThingController;\n\nreturn [ThingController::class];\n")
        ->file('Beta', 'Application/Grouped.php', "<?php\n\nnamespace ".$probe->namespaceOf('Beta')."\\Application;\n\nuse {$alpha}\\Domain\\{Events\\Ok, Models\\Thing as Reached};\n\nfinal class Grouped {}\n");

    $violations = ModuleRules::boundary([$probe->set()]);

    expect($violations)->toHaveCount(2)
        ->and(implode("\n", $violations))->toContain('Http/routes.php')->toContain('Domain\\Models\\Thing');
});

it('REQ-CORE-908 · no hay ningún módulo en app/Modules todavía y el dorado ZFIX es el único registrado: las raíces se recorren igual', function () {
    expect(ModuleSet::application()->modules())->toBe([])
        ->and(ModuleSet::fixtures()->modules())->toBe(['Ajeno', 'Auditoria', 'Demo', 'Zfix'])
        ->and(array_keys(app(ModuleRegistry::class)->all()))->toBe(['ZFIX']);
});

it('REQ-CORE-908 · el dorado ZFIX es caso válido permanente: se analiza y cumple la frontera', function () {
    $zfix = phpFilesUnder(base_path('tests/Fixtures/Modules/Zfix'));

    expect(count($zfix))->toBeGreaterThanOrEqual(5)
        ->and(SourceScan::usesOf(base_path('tests/Fixtures/Modules/Zfix/Domain/Models/FixtureThing.php')))->toContain('App\\Support\\Audit\\Auditable')
        ->and(ModuleRules::boundary(ModuleSet::project()))->toBe([]);
});

it('REQ-CORE-908 · control positivo: un segundo módulo que importa Domain\\Models del dorado ZFIX pone la regla en rojo; uno que importa solo su superficie pública, no', function () {
    $probe = ModuleProbe::create()->module('Beta');
    $zfix = 'Tests\\Fixtures\\Modules\\Zfix';
    $probe->usingFile('Beta', 'Application/Reaches.php', [$zfix.'\\Domain\\Models\\FixtureThing']);

    $violations = ModuleRules::boundary([ModuleSet::fixtures(), $probe->set()]);

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('Beta/Application/Reaches.php')->toContain('FixtureThing')->toContain('fuera de la superficie pública');

    $clean = ModuleProbe::create()->module('Gamma');
    $clean->usingFile('Gamma', 'Application/Reacts.php', [$zfix.'\\Domain\\Contracts\\ThingReader']);

    expect(ModuleRules::boundary([ModuleSet::fixtures(), $clean->set()]))->toBe([]);
});
