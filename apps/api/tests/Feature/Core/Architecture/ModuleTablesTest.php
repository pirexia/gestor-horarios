<?php

use App\Support\Audit\AuditRegistry;
use Tests\Support\Architecture\ModuleProbe;
use Tests\Support\Architecture\ModuleRules;
use Tests\Support\Architecture\ModuleSet;

// Paso 0.10 · REQ-CORE-909 · Propiedad de tablas (DEC-137): una tabla, un módulo dueño (el que la declara en su cobertura de auditoría).

afterEach(fn () => ModuleProbe::removeAll());

/**
 * Dueño de cada tabla de organización: el módulo del modelo con que la declara en su cobertura de auditoría.
 *
 * @param  list<ModuleSet>  $sets
 * @return array<string, string> tabla => espacio de nombres del módulo
 */
function tableOwners(AuditRegistry $registry, array $sets): array
{
    $owners = [];
    foreach ($registry->coverage() as $table => $entry) {
        if (isset($entry['modelo']) && ($module = ModuleRules::moduleOf($sets, $entry['modelo'])) !== null) {
            $owners[$table] = $module;
        }
    }

    return $owners;
}

it('REQ-CORE-909 · el código real cumple: ningún modelo ni migración de un módulo usa una tabla de otro, y los modelos mapean tablas propias', function () {
    $sets = ModuleSet::project();
    $owners = tableOwners(app(AuditRegistry::class), $sets);

    // No es un verde vacío: los modelos del fixture Auditoria se leen y sus tablas tienen dueño.
    expect($owners)->toBe([
        'zfix_things' => 'Tests\Fixtures\Modules\Zfix',
        'audit_probe_items' => 'Tests\Fixtures\Modules\Auditoria',
        'audit_probe_lines' => 'Tests\Fixtures\Modules\Auditoria',
    ])->and(ModuleRules::tables($sets, $owners))->toBe([]);
});

it('REQ-CORE-909 · una sonda válida cumple: cada módulo mapea y migra solo sus tablas', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta')
        ->model('Alpha', 'Domain/Models/Thing.php', 'alpha_things')
        ->migration('Alpha', '2026_01_01_000000_create_alpha_things', ['alpha_things'])
        ->model('Beta', 'Domain/Models/Other.php', 'beta_others')
        ->migration('Beta', '2026_01_01_000000_create_beta_others', ['beta_others']);
    $owners = ['alpha_things' => $probe->namespaceOf('Alpha'), 'beta_others' => $probe->namespaceOf('Beta')];

    expect(ModuleRules::tables([$probe->set()], $owners))->toBe([]);
});

it('REQ-CORE-909 · control positivo: un modelo que mapea la tabla de otro módulo pone la regla en rojo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta')
        ->model('Alpha', 'Domain/Models/Thing.php', 'alpha_things')
        ->model('Beta', 'Domain/Models/Intruder.php', 'alpha_things');
    $owners = ['alpha_things' => $probe->namespaceOf('Alpha')];

    $violations = ModuleRules::tables([$probe->set()], $owners);

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('Beta/Domain/Models/Intruder.php')->toContain('«alpha_things»')->toContain($probe->namespaceOf('Alpha'));
});

it('REQ-CORE-909 · control positivo: un modelo cuya tabla no declara nadie pone la regla en rojo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->model('Alpha', 'Domain/Models/Thing.php', 'alpha_things');

    $violations = ModuleRules::tables([$probe->set()], []);

    expect($violations)->toHaveCount(1)->and($violations[0])->toContain('declarada por nadie');
});

it('REQ-CORE-909 · control positivo: una migración que crea o altera la tabla de otro módulo pone la regla en rojo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->module('Beta')
        ->model('Alpha', 'Domain/Models/Thing.php', 'alpha_things')
        ->migration('Beta', '2026_01_01_000000_touch_alpha_things', ['alpha_things']);
    $owners = ['alpha_things' => $probe->namespaceOf('Alpha')];

    $violations = ModuleRules::tables([$probe->set()], $owners);

    expect($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('Beta/Database/migrations/')->toContain('la migración toca «alpha_things»');
});

it('REQ-CORE-909 · una migración sobre tablas sin dueño de módulo (las del núcleo) no es de otro módulo', function () {
    $probe = ModuleProbe::create()->module('Alpha')->migration('Alpha', '2026_01_01_000000_create_alpha_things', ['alpha_things']);

    expect(ModuleRules::tables([$probe->set()], []))->toBe([]);
});

it('REQ-CORE-909 · control positivo: un modelo de sonda en otro módulo que mapea la tabla del dorado (zfix_things) pone la regla en rojo', function () {
    $probe = ModuleProbe::create()->module('Beta')->model('Beta', 'Domain/Models/Intruder.php', 'zfix_things');
    $sets = [ModuleSet::fixtures(), $probe->set()];
    $owners = tableOwners(app(AuditRegistry::class), $sets);

    $violations = ModuleRules::tables($sets, $owners);

    expect($owners['zfix_things'])->toBe('Tests\\Fixtures\\Modules\\Zfix')
        ->and($violations)->toHaveCount(1)
        ->and($violations[0])->toContain('Beta/Domain/Models/Intruder.php')->toContain('«zfix_things»')->toContain('Tests\\Fixtures\\Modules\\Zfix');
});
