<?php

use Symfony\Component\Process\Process;

// Paso 0.12 · REQ-CORE-934 (T; OPEN-12-06 A) · Arranque de la imagen `prod` con cachés: el entrypoint ejecuta la guarda y
// `optimize` (con `modules:cache`) ANTES del proceso principal y, si cualquiera falla, el contenedor no arranca. Se prueba el
// guion de verdad con un `php` de sustitución que anota lo que se le pide. El E2E de arranque con la imagen es de la entrega 5.

/** Directorio temporal con un `php` de sustitución: anota sus argumentos y falla si el entorno FAKE_PHP_FAIL aparece en ellos. */
function entrypointSandbox(): string
{
    $dir = sys_get_temp_dir().'/entrypoint-'.bin2hex(random_bytes(4));
    mkdir($dir.'/bin', 0777, true);
    file_put_contents($dir.'/bin/php', <<<'SH'
        #!/bin/sh
        echo "php $*" >> "$ENTRYPOINT_LOG"
        case "$*" in *"${FAKE_PHP_FAIL:-@@nunca@@}"*) exit 3 ;; esac
        exit 0
        SH);
    chmod($dir.'/bin/php', 0755);

    return $dir;
}

/**
 * @param  list<string>  $command
 * @return array{exit: int|null, log: list<string>, output: string}
 */
function runEntrypoint(array $command, ?string $failOn = null): array
{
    $dir = entrypointSandbox();
    $log = $dir.'/log';
    $process = new Process(['sh', dirname(__DIR__, 2).'/bin/entrypoint.sh', ...$command], $dir, [
        'PATH' => $dir.'/bin:'.getenv('PATH'),
        'ENTRYPOINT_LOG' => $log,
        'FAKE_PHP_FAIL' => $failOn ?? false,
    ], null, 30);
    $process->run();
    $lines = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    exec('rm -rf '.escapeshellarg($dir));

    return ['exit' => $process->getExitCode(), 'log' => $lines, 'output' => $process->getErrorOutput().$process->getOutput()];
}

const ENTRYPOINT_MAIN = ['sh', '-c', 'echo MAIN >> "$ENTRYPOINT_LOG"'];

it('REQ-CORE-934 · el entrypoint ejecuta la guarda, luego optimize y, solo entonces, el proceso principal', function () {
    $run = runEntrypoint(ENTRYPOINT_MAIN);

    expect($run['exit'])->toBe(0, $run['output'])
        ->and($run['log'])->toBe([
            'php artisan deployment:guard -- sh -c echo MAIN >> "$ENTRYPOINT_LOG"',
            'php artisan optimize',
            'MAIN',
        ]);
});

it('REQ-CORE-934 · si la guarda falla, el contenedor no arranca: ni optimize ni el proceso principal', function () {
    $run = runEntrypoint(ENTRYPOINT_MAIN, failOn: 'deployment:guard');

    expect($run['exit'])->toBe(3)
        ->and($run['log'])->toHaveCount(1)->not->toContain('MAIN');
});

it('REQ-CORE-934 · si optimize (con modules:cache) no puede generar las cachés, el contenedor no arranca', function () {
    $run = runEntrypoint(ENTRYPOINT_MAIN, failOn: 'optimize');

    expect($run['exit'])->toBe(3)
        ->and($run['log'])->not->toContain('MAIN')
        ->and($run['log'])->toHaveCount(2);
});

it('REQ-CORE-934 · sin orden que arrancar el entrypoint se niega (sale con 64) sin ejecutar nada', function () {
    $run = runEntrypoint([]);

    expect($run['exit'])->toBe(64)->and($run['log'])->toBe([]);
});

it('REQ-CORE-934 · optimize incluye modules:cache (lo registra AppServiceProvider con optimizes())', function () {
    $provider = (string) file_get_contents(dirname(__DIR__, 2).'/app/Providers/AppServiceProvider.php');

    expect($provider)->toContain("optimizes(optimize: 'modules:cache', clear: 'modules:clear')");
});

it('REQ-CORE-934 · la etapa prod de la imagen usa el entrypoint y la etapa dev no', function () {
    $containerfile = dirname(__DIR__, 2).'/../../infra/containers/api/Containerfile';
    if (! is_file($containerfile)) {
        $this->markTestSkipped('El repositorio completo no está montado (en el contenedor solo está apps/api).');
    }
    $text = (string) file_get_contents($containerfile);
    [$beforeProd, $prod] = explode('FROM base AS prod', $text, 2) + [1 => ''];

    expect($prod)->toContain('ENTRYPOINT ["sh", "/var/www/html/bin/entrypoint.sh"]')
        ->and($beforeProd)->not->toContain('ENTRYPOINT');
    // Y nada hornea cachés ni valores de entorno en la imagen (OPEN-12-06 C, rechazada).
    expect($text)->not->toMatch('/^RUN .*(config:cache|artisan optimize)/m');
});

// ------------------------------------------------------------------------------------------------------------------------

/** Número de llamadas a la función global `env()` en el código PHP (ignora comentarios, cadenas y métodos como `->env()`). */
function envCallsIn(string $code): int
{
    $tokens = token_get_all($code);
    $count = 0;
    foreach ($tokens as $index => $token) {
        if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || strtolower(ltrim($token[1], '\\')) !== 'env') {
            continue;
        }
        $previous = null;
        for ($i = $index - 1; $i >= 0; $i--) {
            if (! is_array($tokens[$i]) || ! in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $previous = $tokens[$i];
                break;
            }
        }
        $next = null;
        for ($i = $index + 1; $i < count($tokens); $i++) {
            if (! is_array($tokens[$i]) || ! in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $next = $tokens[$i];
                break;
            }
        }
        $isMember = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true);
        if ($next === '(' && ! $isMember) {
            $count++;
        }
    }

    return $count;
}

/** @return list<string> «fichero:n» de cada fichero PHP con llamadas a env() bajo los directorios dados */
function envCallsUnder(string $root, array $directories): array
{
    $found = [];
    foreach ($directories as $directory) {
        if (! is_dir("{$root}/{$directory}")) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && ($n = envCallsIn((string) file_get_contents($file->getPathname()))) > 0) {
                $found[] = substr($file->getPathname(), strlen($root) + 1).':'.$n;
            }
        }
    }

    return $found;
}

it('REQ-CORE-934 · ningún fichero fuera de config/ llama a env() (con la configuración en caché devolvería null)', function () {
    // `bootstrap/cache` lo escribe `optimize`; `vendor` no es código nuestro. `config/` es el único sitio donde env() es válido.
    expect(envCallsUnder(dirname(__DIR__, 2), ['app', 'routes', 'bootstrap', 'database', 'resources', 'lang']))->toBe([]);
});

it('REQ-CORE-934 · el detector de env() encuentra la llamada y no se deja engañar por comentarios, cadenas ni métodos', function () {
    expect(envCallsIn('<?php $a = env("X"); $b = \env ("Y", 1);'))->toBe(2)
        ->and(envCallsIn('<?php // env("X") '."\n".'/** env() */ $s = "env(x)"; $app->env(); Foo::env(); function env() {}'))->toBe(0);
});
