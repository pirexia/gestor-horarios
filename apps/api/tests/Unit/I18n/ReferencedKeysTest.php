<?php

use Tests\Support\I18nSources;

// Paso 0.9 · REQ-CORE-097 · Toda clave literal referenciada en app/ existe en es. Las dinámicas no se cubren (DEC-105).

it('REQ-CORE-097 · toda clave literal de __(), trans(), trans_choice(), Lang::get() y ->translate() en app/ existe en es', function () {
    $defined = I18nSources::flatLang('es');
    $missing = [];
    $literal = 0;
    $dynamic = 0;

    foreach (phpFilesUnder(I18nSources::path('app')) as $file) {
        $keys = I18nSources::referencedKeys((string) file_get_contents($file));
        $dynamic += $keys['dynamic'];
        foreach ($keys['literal'] as $key) {
            $literal++;
            if (! array_key_exists($key, $defined)) {
                $missing[] = str_replace(I18nSources::path().'/', '', $file)." → {$key}";
            }
        }
    }

    expect($literal)->toBeGreaterThan(0)   // no es un verde vacío
        ->and($missing)->toBe([]);

    fwrite(STDERR, "[i18n] claves literales: {$literal}; dinámicas sin cubrir: {$dynamic}\n");
});

it('REQ-CORE-097 · el extractor ve las cuatro formas y cuenta las dinámicas', function () {
    $source = <<<'PHP'
    <?php
    // __('comentado.no') no cuenta
    $a = __('a.uno'); $b = trans("a.dos", ['x' => 1]); $c = trans_choice('a.tres', 2);
    $d = Lang::get('a.cuatro'); $fail('a.cinco')->translate();
    $e = __('a.'.$variable); $f = __($clave); $this->trans('no.es.helper');
    PHP;

    expect(I18nSources::referencedKeys($source))->toBe([
        'literal' => ['a.uno', 'a.dos', 'a.tres', 'a.cuatro', 'a.cinco'],
        'dynamic' => 2,
    ]);
});

it('REQ-CORE-097 · una clave usada y no definida se detecta', function () {
    $defined = I18nSources::flatLang('es');
    $keys = I18nSources::referencedKeys("<?php __('audit.no_existe');")['literal'];

    expect(array_diff($keys, array_keys($defined)))->toBe(['audit.no_existe']);
});
