<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use Pest\Arch\Factories\ObjectDescriptionFactory;
use Throwable;

/**
 * Qué clases usa un fichero PHP, para las reglas de frontera (REQ-CORE-908). Usa el análisis de `arch()` de Pest
 * (`ObjectDescriptionFactory`, sin filtrar las clases de usuario) y, además, una lectura de los `use` para los ficheros sin
 * clase (`routes.php`) y para los que el análisis no puede cargar. Se unen: una vía no oculta lo que ve la otra.
 */
final class SourceScan
{
    /** @return list<string> clases usadas, sin barra inicial, sin repetir y ordenadas */
    public static function usesOf(string $file): array
    {
        $uses = self::importedNames((string) file_get_contents($file));

        try {
            $object = ObjectDescriptionFactory::make($file, false);
            if ($object !== null) {
                foreach ($object->uses->getIterator() as $use) {
                    $uses[] = ltrim((string) $use, '\\');
                }
            }
        } catch (Throwable) {
            // La clase no se puede cargar: queda la lectura de los `use`.
        }

        $uses = array_values(array_unique($uses));
        sort($uses);

        return $uses;
    }

    /** @return list<string> */
    private static function importedNames(string $source): array
    {
        $names = [];

        // `use A\B\C;`, `use A\B\C as D;`, `use function A\f;`
        if (preg_match_all('/^use\s+(?:function\s+|const\s+)?([A-Za-z_\\\\][\w\\\\]*)(?:\s+as\s+\w+)?\s*;/m', $source, $simple)) {
            array_push($names, ...$simple[1]);
        }

        // `use A\B\{C, D\E as F};`
        if (preg_match_all('/^use\s+([A-Za-z_\\\\][\w\\\\]*)\\\\\{([^}]+)\}\s*;/m', $source, $groups, PREG_SET_ORDER)) {
            foreach ($groups as $group) {
                foreach (explode(',', $group[2]) as $member) {
                    $member = trim((string) preg_replace('/\s+as\s+\w+$/', '', trim($member)));
                    if ($member !== '') {
                        $names[] = $group[1].'\\'.$member;
                    }
                }
            }
        }

        return array_map(fn (string $name) => ltrim($name, '\\'), $names);
    }
}
