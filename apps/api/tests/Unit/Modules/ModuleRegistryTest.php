<?php

use App\Support\Modules\InvalidModuleDescriptor;
use App\Support\Modules\ModuleRegistry;
use App\Support\Modules\ModuleRule;
use App\Support\Modules\PermissionDeclaration;
use Tests\Support\FakeModuleDescriptor;
use Tests\TestCase;

// Paso 0.10 · REQ-CORE-902 · Descriptor válido y coherente (registro de módulos en memoria, DEC-130).

uses(TestCase::class);

/** @return ModuleRule la regla que incumple el intento, o falla si no lanza */
function moduleRuleOf(Closure $attempt): ModuleRule
{
    try {
        $attempt();
    } catch (InvalidModuleDescriptor $e) {
        return $e->rule;
    }

    throw new RuntimeException('No lanzó InvalidModuleDescriptor.');
}

function perm(string $key, array $scopes = ['organizacion']): PermissionDeclaration
{
    return new PermissionDeclaration($key, $scopes);
}

it('REQ-CORE-902 · registra un descriptor válido, con dependencias y permisos, y el conjunto es coherente', function () {
    $registry = new ModuleRegistry;
    $registry->register(new FakeModuleDescriptor('CORE'));
    $registry->register(new FakeModuleDescriptor('SCHED', essential: false, dependsOn: ['CORE'], permissions: [
        perm('sched.cuadrante.ver', ['organizacion', 'branch', 'equipo', 'propio']),
        perm('sched.cuadrante.publicar', ['equipo']),
    ]));
    $registry->assertCoherent();

    expect(array_keys($registry->all()))->toBe(['CORE', 'SCHED'])
        ->and($registry->has('SCHED'))->toBeTrue()
        ->and($registry->has('ABS'))->toBeFalse();
});

it('REQ-CORE-902 · rechaza un código repetido', function () {
    $registry = new ModuleRegistry;
    $registry->register(new FakeModuleDescriptor('CORE'));

    expect(moduleRuleOf(fn () => $registry->register(new FakeModuleDescriptor('CORE'))))->toBe(ModuleRule::DuplicateCode);
});

it('REQ-CORE-902 · rechaza un código fuera de ^[A-Z]{2,8}$', function (string $code) {
    expect(moduleRuleOf(fn () => (new ModuleRegistry)->register(new FakeModuleDescriptor($code))))->toBe(ModuleRule::CodeFormat);
})->with(['core', 'A', 'ABCDEFGHI', 'AB1', 'AB_C', '', 'Core']);

it('REQ-CORE-902 · rechaza una dependencia inexistente', function () {
    $registry = new ModuleRegistry;
    $registry->register(new FakeModuleDescriptor('SCHED', dependsOn: ['CORE']));

    expect(moduleRuleOf(fn () => $registry->assertCoherent()))->toBe(ModuleRule::UnknownDependency);
});

it('REQ-CORE-902 · rechaza un ciclo de dependencias, directo, de tres o sobre sí mismo', function (array $edges) {
    $registry = new ModuleRegistry;
    foreach ($edges as $code => $dependsOn) {
        $registry->register(new FakeModuleDescriptor($code, dependsOn: $dependsOn));
    }

    expect(moduleRuleOf(fn () => $registry->assertCoherent()))->toBe(ModuleRule::DependencyCycle);
})->with([
    'directo' => [['AA' => ['BB'], 'BB' => ['AA']]],
    'de tres' => [['AA' => ['BB'], 'BB' => ['CC'], 'CC' => ['AA']]],
    'sobre sí mismo' => [['AA' => ['AA']]],
    'cola que entra en un ciclo' => [['AA' => ['BB'], 'BB' => ['CC'], 'CC' => ['BB']]],
]);

it('REQ-CORE-902 · un diamante de dependencias no es un ciclo', function () {
    $registry = new ModuleRegistry;
    $registry->register(new FakeModuleDescriptor('CORE'));
    $registry->register(new FakeModuleDescriptor('AA', dependsOn: ['CORE']));
    $registry->register(new FakeModuleDescriptor('BB', dependsOn: ['CORE']));
    $registry->register(new FakeModuleDescriptor('DD', dependsOn: ['AA', 'BB']));
    $registry->assertCoherent();

    expect($registry->has('DD'))->toBeTrue();
});

it('REQ-CORE-902 · un esencial que depende de un no esencial es rechazado; el inverso es válido', function () {
    $bad = new ModuleRegistry;
    $bad->register(new FakeModuleDescriptor('TELE', essential: false));
    $bad->register(new FakeModuleDescriptor('CORE', essential: true, dependsOn: ['TELE']));

    expect(moduleRuleOf(fn () => $bad->assertCoherent()))->toBe(ModuleRule::EssentialDependsOnOptional);

    $good = new ModuleRegistry;
    $good->register(new FakeModuleDescriptor('CORE', essential: true));
    $good->register(new FakeModuleDescriptor('TELE', essential: false, dependsOn: ['CORE']));
    $good->assertCoherent();

    expect($good->has('TELE'))->toBeTrue();
});

it('REQ-CORE-902 · rechaza una clave de permiso fuera de modulo.recurso.accion', function (string $key) {
    $registry = new ModuleRegistry;

    expect(moduleRuleOf(fn () => $registry->register(new FakeModuleDescriptor('SCHED', permissions: [perm($key)]))))
        ->toBe(ModuleRule::PermissionKeyFormat);
})->with(['sched.cuadrante', 'sched.cuadrante.ver.mas', 'SCHED.cuadrante.ver', 'sched.Cuadrante.ver', 'sched..ver', 'sched.cuadrante.ver-x', '']);

it('REQ-CORE-902 · rechaza una clave de permiso sin el prefijo del código del módulo', function () {
    expect(moduleRuleOf(fn () => (new ModuleRegistry)->register(new FakeModuleDescriptor('SCHED', permissions: [perm('tele.cuadrante.ver')]))))
        ->toBe(ModuleRule::PermissionKeyPrefix);
});

it('REQ-CORE-902 · rechaza ámbitos vacíos o fuera de organizacion, branch, equipo y propio', function () {
    expect(moduleRuleOf(fn () => (new ModuleRegistry)->register(new FakeModuleDescriptor('SCHED', permissions: [perm('sched.cuadrante.ver', [])]))))
        ->toBe(ModuleRule::ScopesEmpty)
        ->and(moduleRuleOf(fn () => (new ModuleRegistry)->register(new FakeModuleDescriptor('SCHED', permissions: [perm('sched.cuadrante.ver', ['organizacion', 'global'])]))))
        ->toBe(ModuleRule::ScopeUnknown);
});

it('REQ-CORE-902 · el error nombra el módulo y la regla, traducido a es, en y pt_PT', function () {
    $messages = [];
    foreach (['es', 'en', 'pt_PT'] as $locale) {
        app()->setLocale($locale);
        try {
            (new ModuleRegistry)->register(new FakeModuleDescriptor('SCHED', permissions: [perm('tele.cuadrante.ver')]));
        } catch (InvalidModuleDescriptor $e) {
            $messages[$locale] = $e->getMessage();
            expect($e->module)->toBe('SCHED')->and($e->rule)->toBe(ModuleRule::PermissionKeyPrefix);
        }
    }

    expect($messages)->toHaveKeys(['es', 'en', 'pt_PT'])
        ->and(array_unique($messages))->toHaveCount(3);   // un texto por idioma
    foreach ($messages as $message) {
        expect($message)->toContain('SCHED')->toContain('tele.cuadrante.ver')->not->toContain('modules.registry');
    }
});
