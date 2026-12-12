<?php

use Tests\Support\Architecture\ModuleProbe;
use Tests\Support\Architecture\ModuleRules;
use Tests\Support\Architecture\ModuleSet;

// Paso 0.10 · REQ-CORE-910 · Estructura y registro de módulos (DEC-129, DEC-138). Demo, Auditoria y Ajeno quedan fuera solo de esta regla.

afterEach(fn () => ModuleProbe::removeAll());

/** @return list<string> directorios de idioma del registro */
function registryDirectories(): array
{
    return array_values(config('locales.languages'));
}

it('REQ-CORE-910 · los módulos reales y el dorado cumplen la estructura', function () {
    foreach (ModuleSet::project() as $set) {
        expect(ModuleRules::structure($set, registryDirectories()))->toBe([]);
    }
});

it('REQ-CORE-910 · solo Demo, Auditoria y Ajeno quedan fuera de la regla de estructura (DEC-138), y solo de esta', function () {
    expect(ModuleSet::STRUCTURE_EXEMPT)->toBe(['Demo', 'Auditoria', 'Ajeno'])
        ->and(ModuleSet::fixtures()->structureExempt)->toBe(['Demo', 'Auditoria', 'Ajeno'])
        ->and(ModuleSet::application()->structureExempt)->toBe([]);
});

it('REQ-CORE-910 · una sonda válida cumple: proveedor descubrible, descriptor, idiomas, test y modelos en Domain/Models', function () {
    $probe = ModuleProbe::create()->module('Alpha')->model('Alpha', 'Domain/Models/Thing.php', 'alpha_things');

    expect(ModuleRules::structure($probe->set(), registryDirectories()))->toBe([]);
});

it('REQ-CORE-910 · una sonda cuyo directorio es el código en PascalCase cumple (ONCALL → Oncall)', function () {
    $probe = ModuleProbe::create()->module('Oncall', ['code' => 'ONCALL']);

    expect(ModuleRules::structure($probe->set(), registryDirectories()))->toBe([]);
});

it('REQ-CORE-910 · control positivo: cada carencia pone la regla en rojo', function (string $case, string $expected) {
    $probe = match ($case) {
        'sin proveedor' => ModuleProbe::create()->module('Alpha', ['provider' => false]),
        'proveedor sin descriptor' => ModuleProbe::create()->module('Alpha', ['describes' => false]),
        'código distinto del directorio' => ModuleProbe::create()->module('Alpha', ['code' => 'BETA']),
        'falta un idioma' => ModuleProbe::create()->module('Alpha', ['languages' => ['es', 'en']]),
        'falta el idioma por defecto' => ModuleProbe::create()->module('Alpha', ['languages' => ['en', 'pt_PT']]),
        'modelo fuera de Domain/Models' => ModuleProbe::create()->module('Alpha')->model('Alpha', 'Infrastructure/Thing.php', 'alpha_things'),
        'modelo en Models (como Auditoria)' => ModuleProbe::create()->module('Alpha')->model('Alpha', 'Models/Thing.php', 'alpha_things'),
        'sin tests en tests/Feature/<Modulo>' => ModuleProbe::create()->module('Alpha', ['tests' => false]),
    };

    $violations = ModuleRules::structure($probe->set(), registryDirectories());

    expect($violations)->not->toBe([])->and(implode("\n", $violations))->toContain($expected);
})->with([
    ['sin proveedor', 'sin proveedor descubrible'],
    ['proveedor sin descriptor', 'sin descriptor'],
    ['código distinto del directorio', 'no corresponde al directorio'],
    ['falta un idioma', 'falta el fichero de idioma pt_PT/alpha.php'],
    ['falta el idioma por defecto', 'falta el fichero de idioma es/alpha.php'],
    ['modelo fuera de Domain/Models', 'modelo fuera de Domain/Models/'],
    ['modelo en Models (como Auditoria)', 'modelo fuera de Domain/Models/'],
    ['sin tests en tests/Feature/<Modulo>', 'sin tests en tests/Feature/Alpha/'],
]);

it('REQ-CORE-910 · control positivo: un módulo exento de la regla de estructura no la incumple aunque le falte todo', function () {
    $probe = ModuleProbe::create()->module('Alpha', ['provider' => false, 'tests' => false, 'languages' => []]);
    $set = $probe->set();
    $exempt = new ModuleSet($set->root, $set->namespace, $set->langPath, $set->testsPath, ['Alpha']);

    expect(ModuleRules::structure($set, registryDirectories()))->not->toBe([])
        ->and(ModuleRules::structure($exempt, registryDirectories()))->toBe([]);
});
