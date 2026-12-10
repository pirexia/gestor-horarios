<?php

use Symfony\Component\Process\Process;
use Tests\Support\I18nSources;

// Paso 0.9 · REQ-CORE-095 · Registro de idiomas de la API e idioma por defecto (DEC-104). No arranca la aplicación.

/** Valor de `config/app.php` evaluado en un subproceso SIN APP_LOCALE ni APP_FALLBACK_LOCALE: no depende del .env. */
function appConfigWithoutLocaleEnv(): array
{
    $process = new Process(
        [PHP_BINARY, '-r', 'require "vendor/autoload.php"; $c = require "config/app.php"; echo json_encode([$c["locale"], $c["fallback_locale"]]);'],
        I18nSources::path(),
        ['APP_LOCALE' => false, 'APP_FALLBACK_LOCALE' => false],
    );
    $process->mustRun();

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

it('REQ-CORE-095 · sin APP_LOCALE el idioma y el de respaldo son es-ES (directorio es)', function () {
    expect(appConfigWithoutLocaleEnv())->toBe(['es', 'es']);
});

it('REQ-CORE-095 · el registro asocia es-ES, en y pt-PT a es, en y pt_PT y el idioma por defecto está en él', function () {
    $config = require I18nSources::path('config/locales.php');

    expect($config['languages'])->toBe(['es-ES' => 'es', 'en' => 'en', 'pt-PT' => 'pt_PT'])
        ->and($config['default'])->toBe('es-ES')
        ->and($config['languages'])->toHaveKey($config['default']);
});

it('REQ-CORE-095 · cada idioma del registro tiene su directorio en lang/ y cada directorio está en el registro', function () {
    expect(array_values(I18nSources::registry()))->toEqualCanonicalizing(I18nSources::langDirectories());
});

it('REQ-CORE-095 · cada idioma del registro tiene los mismos ficheros de idioma', function () {
    $reference = I18nSources::groups('es');
    expect($reference)->not->toBe([]);
    foreach (I18nSources::registry() as $directory) {
        expect(I18nSources::groups($directory))->toBe($reference);
    }
});

it('REQ-CORE-095 · el registro de la API coincide con el de la web (se salta si apps/web no está montado)', function () {
    preg_match_all("/code:\\s*'([^']+)'/", (string) file_get_contents(I18nSources::path('../web/src/i18n/languages.ts')), $m);

    expect($m[1])->not->toBe([])
        ->and($m[1])->toEqualCanonicalizing(array_keys(I18nSources::registry()));
})->skip(fn () => ! is_file(I18nSources::path('../web/src/i18n/languages.ts')), 'apps/web no está montado en este contenedor: el cruce lo hace lint:i18n de la web (DEC-108).');
