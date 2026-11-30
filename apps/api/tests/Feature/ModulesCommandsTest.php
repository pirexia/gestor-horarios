<?php

use Tests\Fixtures\Modules\Demo\Infrastructure\DemoServiceProvider;

// La caché de módulos que `optimize` genera y borra en el despliegue.

afterEach(fn () => @unlink(base_path('bootstrap/cache/modules.php')));

it('modules:cache escribe la lista de proveedores y modules:clear la borra', function () {
    $this->artisan('modules:cache')->assertSuccessful();

    expect(base_path('bootstrap/cache/modules.php'))->toBeFile()
        ->and(require base_path('bootstrap/cache/modules.php'))->toBeArray();

    $this->artisan('modules:clear')->assertSuccessful();

    expect(file_exists(base_path('bootstrap/cache/modules.php')))->toBeFalse();
});

it('optimize incluye la caché de módulos', function () {
    $this->artisan('optimize')->assertSuccessful();

    expect(base_path('bootstrap/cache/modules.php'))->toBeFile();

    $this->artisan('optimize:clear')->assertSuccessful();

    expect(file_exists(base_path('bootstrap/cache/modules.php')))->toBeFalse();
});

it('un proveedor descubierto se registra en la aplicación', function () {
    $this->app->register(DemoServiceProvider::class);

    expect($this->app->make('fixtures.demo.registered'))->toBeTrue();
});
