<?php

use Tests\Support\I18nSources;

// Paso 0.9 · REQ-CORE-098 · Literales visibles prohibidos en app/ (DEC-107). Las excepciones internas quedan fuera.

it('REQ-CORE-098 · app/ no contiene abort() con texto, «message» con texto, withMessages con textos ni $fail() sin ->translate()', function () {
    $files = phpFilesUnder(I18nSources::path('app'));
    $violations = [];
    foreach ($files as $file) {
        foreach (I18nSources::literalViolations((string) file_get_contents($file)) as $v) {
            $violations[] = str_replace(I18nSources::path().'/', '', $file).': '.$v;
        }
    }

    expect($files)->not->toBe([])
        ->and($violations)->toBe([]);
});

it('REQ-CORE-098 · un fixture no commiteado con abort(404, \'No existe\') hace fallar el test de contenido', function () {
    $dir = sys_get_temp_dir().'/i18n-literals-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/Fixture.php', "<?php\nabort(404, 'No existe');\n");

    try {
        $violations = [];
        foreach (phpFilesUnder($dir) as $file) {
            $violations = [...$violations, ...I18nSources::literalViolations((string) file_get_contents($file))];
        }
    } finally {
        unlink($dir.'/Fixture.php');
        rmdir($dir);
    }

    expect($violations)->toBe(['abort() con texto (línea 2)']);
});

it('REQ-CORE-098 · detecta cada forma prohibida y deja pasar los casos con clave', function () {
    $bad = [
        'abort() con texto' => "<?php abort(403, 'Prohibido');",
        'abort() con texto ' => '<?php abort_if($x, 404, "No existe");',
        '«message» con texto' => "<?php return response()->json(['message' => 'Hola']);",
        'ValidationException::withMessages con texto' => "<?php throw ValidationException::withMessages(['email' => 'Mal']);",
        '$fail() con texto sin ->translate()' => "<?php \$fail('El campo no vale');",
    ];
    foreach ($bad as $source) {
        expect(I18nSources::literalViolations($source))->not->toBe([], $source);
    }

    $good = [
        '<?php abort(404);',
        "<?php abort(404, __('errors.not_found'));",
        "<?php return response()->json(['message' => __('errors.x')]);",
        "<?php throw ValidationException::withMessages(['email' => __('errors.x')]);",
        "<?php \$fail('timezones.invalid')->translate();",
        "<?php // abort(404, 'comentado')\n throw new RuntimeException('interna, no visible');",
    ];
    foreach ($good as $source) {
        expect(I18nSources::literalViolations($source))->toBe([], $source);
    }
});
