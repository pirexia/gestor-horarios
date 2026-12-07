<?php

use App\Support\Database\PlatformConnectionForbidden;
use App\Support\Database\PlatformConnectionGuard;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\Http\TouchesResolverConnection;

// Paso 0.8 · Entrega 1 · Guarda de la conexión del cuarto rol (D-50, DEC-75; REQ-CORE-073, mismo patrón que REQ-CORE-032 y 056).
// La guarda es una lista cerrada de conexiones privilegiadas (`pgsql_platform`, `pgsql_resolver`): cada una se prueba por separado,
// de modo que quitar una de la lista pone en rojo el test de esa conexión y no el de la otra.

it('REQ-CORE-073 · la guarda cubre exactamente pgsql_platform y pgsql_resolver, con sus roles', function () {
    expect(PlatformConnectionGuard::CONNECTIONS)->toBe([
        'pgsql_platform' => 'horarios_platform',
        'pgsql_resolver' => 'horarios_resolver',
    ]);
});

it('REQ-CORE-073 · resolver pgsql_resolver durante una petición HTTP lanza la excepción y no abre la conexión; terminada la petición vuelve a resolverse en consola', function () {
    // Fuera de una petición (consola) se resuelve con normalidad.
    expect(DB::connection('pgsql_resolver')->selectOne('select current_user as u')->u)->toBe('horarios_resolver');

    Route::get('/__sonda/resolutor', fn () => DB::connection('pgsql_resolver')->select('select 1'));

    Exceptions::fake();
    $this->get('/__sonda/resolutor')->assertStatus(500);
    Exceptions::assertReported(fn (PlatformConnectionForbidden $e) => str_contains($e->getMessage(), 'pgsql_resolver') && str_contains($e->getMessage(), 'petición HTTP'));

    // La conexión resuelta antes se purgó al empezar la petición y la nueva no llegó a abrirse.
    expect(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();

    expect(DB::connection('pgsql_resolver')->selectOne('select current_user as u')->u)->toBe('horarios_resolver');
});

it('REQ-CORE-073 · la guarda de HTTP de pgsql_resolver es independiente de la de pgsql_platform', function () {
    Route::get('/__sonda/plataforma-sola', fn () => DB::connection('pgsql_platform')->select('select 1'));

    Exceptions::fake();
    $this->get('/__sonda/plataforma-sola')->assertStatus(500);
    Exceptions::assertReported(fn (PlatformConnectionForbidden $e) => str_contains($e->getMessage(), 'pgsql_platform'));
    expect(array_key_exists('pgsql_platform', DB::getConnections()))->toBeFalse();
});

it('REQ-CORE-073 · un middleware global que usa pgsql_resolver antes del enrutador también lanza la excepción', function () {
    $this->app->make(Kernel::class)->prependMiddleware(TouchesResolverConnection::class);

    Exceptions::fake();
    $this->get('/__sonda/no-existe');
    Exceptions::assertReported(fn (PlatformConnectionForbidden $e) => str_contains($e->getMessage(), 'pgsql_resolver'));
    expect(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();
});

it('REQ-CORE-073 · dentro de un trabajo de organización pgsql_resolver lanza y no se abre; una conexión resuelta antes no la hereda el trabajo', function () {
    $guard = app(PlatformConnectionGuard::class);

    expect(DB::connection('pgsql_resolver')->selectOne('select current_user as u')->u)->toBe('horarios_resolver');   // resuelta fuera del trabajo

    $guard->enterOrganizationJob();
    try {
        expect(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();   // se purgó al entrar (sec B3)
        expect(fn () => DB::connection('pgsql_resolver')->select('select 1'))
            ->toThrow(PlatformConnectionForbidden::class, 'pgsql_resolver');
        expect(array_key_exists('pgsql_resolver', DB::getConnections()))->toBeFalse();
    } finally {
        $guard->leaveOrganizationJob();
    }

    // Terminado el trabajo vuelve a poder usarse (consola).
    expect(DB::connection('pgsql_resolver')->selectOne('select current_user as u')->u)->toBe('horarios_resolver');
});

it('REQ-CORE-073 · dentro de un trabajo de organización pgsql_platform sigue vetada tras generalizar la guarda', function () {
    $guard = app(PlatformConnectionGuard::class);
    $guard->enterOrganizationJob();
    try {
        expect(fn () => DB::connection('pgsql_platform')->select('select 1'))->toThrow(PlatformConnectionForbidden::class, 'pgsql_platform');
    } finally {
        $guard->leaveOrganizationJob();
    }
});
