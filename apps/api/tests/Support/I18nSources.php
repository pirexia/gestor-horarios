<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Lectura de los ficheros de idioma y del código de `app/` para los tests de i18n de la API (REQ-CORE-095 a 098).
 * Todo es análisis de texto y de `lang/`: no arranca la aplicación.
 */
final class I18nSources
{
    /** Ruta bajo `apps/api` sin depender de la aplicación (los tests Unit no la arrancan). */
    public static function path(string $relative = ''): string
    {
        return dirname(__DIR__, 2).($relative === '' ? '' : '/'.$relative);
    }

    /** @return array<string, string> código BCP-47 => directorio de `lang/` */
    public static function registry(): array
    {
        /** @var array{default: string, languages: array<string, string>} $config */
        $config = require self::path('config/locales.php');

        return $config['languages'];
    }

    /** @return list<string> directorios de idioma presentes en `lang/` */
    public static function langDirectories(): array
    {
        $dirs = array_map('basename', glob(self::path('lang/*'), GLOB_ONLYDIR) ?: []);
        sort($dirs);

        return $dirs;
    }

    /** @return list<string> grupos (ficheros .php) de un directorio de idioma */
    public static function groups(string $directory): array
    {
        $groups = array_map(fn (string $f) => basename($f, '.php'), glob(self::path("lang/{$directory}/*.php")) ?: []);
        sort($groups);

        return $groups;
    }

    /**
     * Textos de un idioma aplanados: `grupo.clave.subclave` => texto.
     *
     * @return array<string, mixed>
     */
    public static function flatLang(string $directory): array
    {
        $flat = [];
        foreach (self::groups($directory) as $group) {
            $flat += self::flatten((array) require self::path("lang/{$directory}/{$group}.php"), $group);
        }

        return $flat;
    }

    /** @return array<string, mixed> */
    public static function flatten(array $tree, string $prefix = ''): array
    {
        $flat = [];
        foreach ($tree as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $flat += self::flatten($value, $path);
            } else {
                $flat[$path] = $value;
            }
        }

        return $flat;
    }

    /** @return list<string> parámetros `:nombre` de un texto, sin repetir y ordenados */
    public static function parameters(string $text): array
    {
        preg_match_all('/(?<![A-Za-z0-9]):([A-Za-z_]\w*)/', $text, $m);
        $params = array_values(array_unique($m[1]));
        sort($params);

        return $params;
    }

    /**
     * Diferencias entre idiomas: claves ausentes, valores vacíos o no textuales y parámetros distintos respecto del primero.
     *
     * @param  array<string, array<string, mixed>>  $flatByLocale  directorio => textos aplanados
     * @return list<string>
     */
    public static function parityProblems(array $flatByLocale): array
    {
        $problems = [];
        $reference = array_key_first($flatByLocale);
        $allKeys = [];
        foreach ($flatByLocale as $flat) {
            $allKeys += array_fill_keys(array_keys($flat), true);
        }

        foreach ($flatByLocale as $locale => $flat) {
            foreach (array_keys($allKeys) as $key) {
                if (! array_key_exists($key, $flat)) {
                    $problems[] = "{$locale}: falta la clave {$key}";

                    continue;
                }
                if (! is_string($flat[$key]) || trim($flat[$key]) === '') {
                    $problems[] = "{$locale}: valor vacío o no textual en {$key}";

                    continue;
                }
                $base = $flatByLocale[$reference][$key] ?? null;
                if (is_string($base) && self::parameters($flat[$key]) !== self::parameters($base)) {
                    $problems[] = "{$locale}: parámetros de {$key} distintos de {$reference} (".implode(',', self::parameters($flat[$key])).' frente a '.implode(',', self::parameters($base)).')';
                }
            }
        }

        return $problems;
    }

    /** Código sin comentarios (los comentarios mencionan construcciones prohibidas sin ejecutarlas). */
    public static function codeWithoutComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                $out .= in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($token[1], "\n")) : $token[1];
            } else {
                $out .= $token;
            }
        }

        return $out;
    }

    /**
     * Claves literales de i18n en un código: `__()`, `trans()`, `trans_choice()`, `Lang::get()` y `$fail('…')->translate()`.
     *
     * @return array{literal: list<string>, dynamic: int}
     */
    public static function referencedKeys(string $source): array
    {
        $code = self::codeWithoutComments($source);
        $literal = [];
        $dynamic = 0;

        preg_match_all('/(?<![\w>$:])(?:__|trans|trans_choice)\(\s*(?<arg>[^,)]*)/', $code, $calls);
        $callArgs = $calls['arg'];
        preg_match_all('/\bLang::get\(\s*(?<arg>[^,)]*)/', $code, $lang);
        $callArgs = array_merge($callArgs, $lang['arg']);
        preg_match_all('/\$fail\(\s*(?<arg>[^)]*?)\s*\)\s*->translate\(/', $code, $fail);
        $callArgs = array_merge($callArgs, $fail['arg']);

        foreach ($callArgs as $arg) {
            $arg = trim($arg);
            if (preg_match('/^([\'"])(.+)\1$/s', $arg, $m) === 1 && ! str_contains($m[2], '$')) {
                $literal[] = $m[2];
            } else {
                $dynamic++;   // variable, concatenación o expresión: solo la cubre el manejador de clave ausente (DEC-105)
            }
        }

        return ['literal' => $literal, 'dynamic' => $dynamic];
    }

    /**
     * Literales visibles prohibidos en la API (DEC-107, REQ-CORE-098): patrón => número de línea de cada aparición.
     *
     * @return list<string> «descripción (línea N)»
     */
    public static function literalViolations(string $source): array
    {
        $code = self::codeWithoutComments($source);
        $rules = [
            'abort() con texto' => '/\babort(?:_if|_unless)?\s*\((?:[^;]*?,)?\s*\d{3}\s*,\s*[\'"]/s',
            '«message» con texto' => '/[\'"]message[\'"]\s*=>\s*[\'"]/',
            'ValidationException::withMessages con texto' => '/withMessages\s*\(\s*\[[^\]]*?=>\s*[\'"]/s',
            '$fail() con texto sin ->translate()' => '/\$fail\(\s*([\'"])[^\'"]*\s[^\'"]*\1\s*\)(?!\s*->translate)/',
        ];

        $violations = [];
        foreach ($rules as $label => $pattern) {
            if (preg_match_all($pattern, $code, $m, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($m[0] as [, $offset]) {
                    $violations[] = $label.' (línea '.(substr_count(substr($code, 0, $offset), "\n") + 1).')';
                }
            }
        }

        return $violations;
    }
}
