<?php

use App\Support\I18n\MissingKeyHandler;
use App\Support\I18n\MissingTranslationKey;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

// Paso 0.9 · REQ-CORE-097 · Clave ausente en ejecución (DEC-105).

uses(TestCase::class);

it('REQ-CORE-097 · en testing una clave inexistente lanza y una existente no', function () {
    $this->app->setLocale('es');
    expect(fn () => __('inexistente.clave'))->toThrow(MissingTranslationKey::class)
        ->and(__('audit.console.platform_trail_in_transaction'))->toStartWith('La fila del rastro');
});

it('REQ-CORE-097 · en local también lanza', function () {
    $this->app['env'] = 'local';

    expect(fn () => __('inexistente.clave'))->toThrow(MissingTranslationKey::class);
});

it('REQ-CORE-097 · en producción registra i18n.missing_key sin datos personales y devuelve la clave si ni es-ES la tiene', function () {
    $this->app['env'] = 'production';
    $this->app->setLocale('es');
    Log::spy();

    expect(__('inexistente.clave', ['email' => 'ana@example.com']))->toBe('inexistente.clave');

    Log::shouldHaveReceived('warning')->once()->with(MissingKeyHandler::EVENT, [
        'event.category' => 'i18n',
        'key' => 'inexistente.clave',
        'locale' => 'es',
    ]);
});

it('REQ-CORE-097 · en producción una clave solo en es-ES se muestra en es-ES con sus parámetros, aunque el idioma y el respaldo sean otros', function () {
    $this->app['env'] = 'production';
    config()->set('app.fallback_locale', 'en');
    $this->app->setLocale('pt_PT');
    $this->app['translator']->addLines(['solo_es.saludo' => 'Hola :nombre'], 'es');
    Log::spy();

    expect(__('solo_es.saludo', ['nombre' => 'Ana']))->toBe('Hola Ana');

    Log::shouldHaveReceived('warning')->once()->with(MissingKeyHandler::EVENT, [
        'event.category' => 'i18n',
        'key' => 'solo_es.saludo',
        'locale' => 'pt_PT',
    ]);
});

it('REQ-CORE-097 · las claves del framework (validation.*) no pasan por el manejador', function () {
    expect(__('validation.clave_inexistente_del_framework'))->toBe('validation.clave_inexistente_del_framework');
});
