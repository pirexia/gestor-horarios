<?php

use Tests\Support\I18nSources;

// Paso 0.9 · REQ-CORE-096 · Paridad de claves, valores no vacíos y parámetros entre es, en y pt_PT (API).

function flatLangByLocale(): array
{
    $byLocale = [];
    foreach (I18nSources::registry() as $directory) {
        $byLocale[$directory] = I18nSources::flatLang($directory);
    }

    return $byLocale;
}

it('REQ-CORE-096 · es, en y pt_PT tienen las mismas claves, ningún valor vacío y los mismos parámetros', function () {
    $byLocale = flatLangByLocale();

    expect($byLocale['es'])->not->toBe([])
        ->and(I18nSources::parityProblems($byLocale))->toBe([]);
});

it('REQ-CORE-096 · el comparador detecta una clave solo en es, un valor vacío y un parámetro renombrado', function () {
    $good = ['a.b' => 'Hola :attribute', 'a.c' => 'Adiós'];

    expect(I18nSources::parityProblems(['es' => $good, 'en' => $good, 'pt_PT' => $good]))->toBe([])
        ->and(I18nSources::parityProblems(['es' => $good + ['a.solo' => 'x'], 'en' => $good, 'pt_PT' => $good]))
        ->toBe(['en: falta la clave a.solo', 'pt_PT: falta la clave a.solo'])
        ->and(I18nSources::parityProblems(['es' => $good, 'en' => ['a.b' => ' ', 'a.c' => 'Bye'], 'pt_PT' => $good]))
        ->toBe(['en: valor vacío o no textual en a.b'])
        ->and(I18nSources::parityProblems(['es' => $good, 'en' => $good, 'pt_PT' => ['a.b' => 'Olá :campo', 'a.c' => 'Adeus']]))
        ->toBe(['pt_PT: parámetros de a.b distintos de es (campo frente a attribute)']);
});

it('REQ-CORE-096 · REQ-CORE-903 · la paridad cubre también los ficheros de idioma de los módulos de fixture (tests/Fixtures/lang, DEC-148 e)', function () {
    $byLocale = [];
    foreach (I18nSources::registry() as $directory) {
        $flat = [];
        foreach (glob(I18nSources::path("tests/Fixtures/lang/{$directory}/*.php")) ?: [] as $file) {
            $flat += I18nSources::flatten((array) require $file, basename($file, '.php'));
        }
        $byLocale[$directory] = $flat;
    }

    expect($byLocale['es'])->toHaveKey('zfix.name')   // no es un verde vacío: el dorado ZFIX está
        ->and(I18nSources::parityProblems($byLocale))->toBe([]);
});
