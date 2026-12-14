<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use Pest\Arch\Factories\ObjectDescriptionFactory;
use PhpToken;
use Throwable;

/**
 * Qué clases usa un fichero PHP, para las reglas de frontera (REQ-CORE-908). Usa el análisis de `arch()` de Pest
 * (`ObjectDescriptionFactory`, sin filtrar las clases de usuario) y, además, una lectura con `PhpToken` de los `use` y de los
 * nombres totalmente cualificados en línea, para los ficheros sin clase (`routes.php`) y para los que el análisis no puede cargar. Se unen: una vía no oculta lo que ve la otra.
 */
final class SourceScan
{
    /** @return list<string> clases usadas, sin barra inicial, sin repetir y ordenadas */
    public static function usesOf(string $file): array
    {
        $uses = self::referencedNames((string) file_get_contents($file));

        try {
            $object = ObjectDescriptionFactory::make($file, false);
            if ($object !== null) {
                foreach ($object->uses->getIterator() as $use) {
                    $uses[] = ltrim((string) $use, '\\');
                }
            }
        } catch (Throwable) {
            // La clase no se puede cargar: queda la lectura con `PhpToken`.
        }

        $uses = array_values(array_unique($uses));
        sort($uses);

        return $uses;
    }

    /**
     * Clases que nombra un fichero, leídas con `PhpToken` (no con expresiones regulares): importaciones `use` en cualquier
     * posición (simples, con alias, agrupadas, de rasgos), nombres totalmente cualificados en línea
     * (`\\A\\B::class`) y nombres cualificados relativos, resueltos contra los alias y el espacio de nombres. Sirve también a
     * los ficheros sin clase (`routes.php`). Los `use` de un *closure* (`use ($x)`) se ignoran.
     *
     * @return list<string>
     */
    private static function referencedNames(string $source): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $token): bool => ! $token->isIgnorable()));
        $count = count($tokens);
        $names = [];
        $aliases = [];
        $namespace = '';
        $isName = static fn (?PhpToken $token): bool => $token !== null && $token->is([T_NAME_QUALIFIED, T_STRING]);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token->is(T_NAMESPACE)) {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && $next->is([T_NAME_QUALIFIED, T_STRING])) {
                    $namespace = $next->text;
                    $i++;
                }

                continue;
            }

            if ($token->is(T_USE)) {
                $next = $tokens[$i + 1] ?? null;
                if ($next === null || $next->text === '(') {
                    continue;
                }

                $j = $i + 1;
                if ($tokens[$j]->is([T_FUNCTION, T_CONST])) {
                    $j++;
                }

                while ($j < $count && $tokens[$j]->text !== ';' && $tokens[$j]->text !== '{') {
                    $current = $tokens[$j];
                    if ($current->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING])) {
                        $name = ltrim($current->text, '\\');
                        if (($tokens[$j + 1] ?? null)?->is(T_NS_SEPARATOR) && ($tokens[$j + 2] ?? null)?->text === '{') {
                            $j += 3;
                            while ($j < $count && $tokens[$j]->text !== '}') {
                                if ($tokens[$j]->is([T_FUNCTION, T_CONST])) {
                                    $j++;
                                }
                                if ($isName($tokens[$j] ?? null)) {
                                    $member = $name.'\\'.$tokens[$j]->text;
                                    $names[] = $member;
                                    $alias = ($tokens[$j + 1] ?? null)?->is(T_AS) ? ($tokens[$j + 2]->text ?? '') : (string) substr(strrchr('\\'.$member, '\\'), 1);
                                    $aliases[$alias] = $member;
                                    if (($tokens[$j + 1] ?? null)?->is(T_AS)) {
                                        $j += 2;
                                    }
                                }
                                $j++;
                            }

                            continue;
                        }

                        $names[] = $name;
                        $alias = ($tokens[$j + 1] ?? null)?->is(T_AS) ? ($tokens[$j + 2]->text ?? '') : (string) substr(strrchr('\\'.$name, '\\'), 1);
                        $aliases[$alias] = $name;
                        if (($tokens[$j + 1] ?? null)?->is(T_AS)) {
                            $j += 2;
                        }
                    }
                    $j++;
                }
                $i = $j;

                continue;
            }

            if ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $names[] = ltrim($token->text, '\\');
            } elseif ($token->is(T_NAME_QUALIFIED)) {
                [$first, $rest] = explode('\\', $token->text, 2) + [1 => ''];
                $names[] = isset($aliases[$first]) ? $aliases[$first].'\\'.$rest : ($namespace !== '' ? $namespace.'\\'.$token->text : $token->text);
            }
        }

        return $names;
    }
}
