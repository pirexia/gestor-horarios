<?php

declare(strict_types=1);

namespace App\Support\Modules\Generator;

use RuntimeException;

/**
 * Renderizado de los *stubs* versionados de `make:module` (`stubs/*.stub`). Sustituye `{{ variable }}` y admite bloques
 * `{% if bandera %}` … `{% endif %}` (también `{% if !bandera %}`), cada marca en su propia línea y sin anidar. La salida
 * solo depende de la petición: ni reloj ni azar (REQ-CORE-911, byte a byte).
 */
final class StubRenderer
{
    /** Versión de los *stubs*: sube cuando cambia lo que generan (y obliga a regenerar el *fixture* dorado). */
    public const VERSION = 1;

    /**
     * @param  array<string, string>  $variables
     * @param  array<string, bool>  $flags
     */
    public static function render(string $stub, array $variables, array $flags = []): string
    {
        $path = __DIR__.'/stubs/'.$stub.'.stub';
        $source = is_file($path) ? (string) file_get_contents($path) : throw new RuntimeException("Stub inexistente: {$stub}");

        $output = [];
        $skipping = false;
        foreach (explode("\n", $source) as $line) {
            if (preg_match('/^\s*\{% if (!?)(\w+) %\}\s*$/', $line, $open) === 1) {
                $skipping = ($flags[$open[2]] ?? false) === ($open[1] === '!');

                continue;
            }
            if (preg_match('/^\s*\{% endif %\}\s*$/', $line) === 1) {
                $skipping = false;

                continue;
            }
            if (! $skipping) {
                $output[] = $line;
            }
        }

        $replace = ['{{ version }}' => (string) self::VERSION];
        foreach ($variables as $key => $value) {
            $replace['{{ '.$key.' }}'] = $value;
        }

        return strtr(implode("\n", $output), $replace);
    }
}
