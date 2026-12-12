<?php

use App\Providers\AppServiceProvider;
use App\Support\Modules\InvalidModuleDescriptor;
use App\Support\Modules\ModuleRegistry;
use App\Support\Modules\ModuleRule;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeModuleDescriptor;

// Paso 0.10 · REQ-CORE-902 · El registro vive en el contenedor, el arranque lo valida y NO escribe en `modules` ni `permissions`.

it('REQ-CORE-902 · el registro es un único servicio en memoria del contenedor', function () {
    expect(app(ModuleRegistry::class))->toBeInstanceOf(ModuleRegistry::class)
        ->and(app(ModuleRegistry::class))->toBe(app(ModuleRegistry::class));
});

it('REQ-CORE-902 · el arranque falla con un error tipado si el conjunto de descriptores no es coherente', function () {
    app(ModuleRegistry::class)->register(new FakeModuleDescriptor('SCHED', dependsOn: ['NOEXISTE']));

    $thrown = null;
    try {
        (new AppServiceProvider(app()))->boot();
    } catch (InvalidModuleDescriptor $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($thrown->module)->toBe('SCHED')
        ->and($thrown->rule)->toBe(ModuleRule::UnknownDependency);
});

it('REQ-CORE-902 · registrar y validar módulos no escribe en modules ni en permissions (DEC-55)', function () {
    $count = fn (string $table): int => (int) DB::selectOne("select count(*) as n from {$table}")->n;
    $before = [$count('modules'), $count('permissions')];

    $registry = app(ModuleRegistry::class);
    $registry->register(new FakeModuleDescriptor('CORE'));
    $registry->register(new FakeModuleDescriptor('SCHED', essential: false, dependsOn: ['CORE']));
    $registry->assertCoherent();

    expect([$count('modules'), $count('permissions')])->toBe($before);
});
