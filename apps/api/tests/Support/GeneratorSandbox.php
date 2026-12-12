<?php

declare(strict_types=1);

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Directorio temporal de los tests del generador `make:module` (spec 0.10 §11.1): ningún test escribe en `app/Modules` ni en
 * el árbol de trabajo salvo aquí, bajo `tests/Fixtures/_generated/` (el único destino que el generador admite fuera de sus
 * valores por defecto, DEC-148 a), y se borra al terminar. Tiene la misma disposición que el dorado: `Modules/`, `lang/` y
 * `tests/` hermanos.
 */
final class GeneratorSandbox
{
    /** @var list<self> */
    private static array $created = [];

    private function __construct(public readonly string $relative) {}

    public static function create(): self
    {
        $sandbox = new self('tests/Fixtures/_generated/'.bin2hex(random_bytes(4)));
        mkdir($sandbox->absolute(), 0775, true);
        self::$created[] = $sandbox;

        return $sandbox;
    }

    public static function removeAll(): void
    {
        foreach (self::$created as $sandbox) {
            $sandbox->remove();
        }
        self::$created = [];
        $root = base_path('tests/Fixtures/_generated');
        if (is_dir($root) && (glob($root.'/*') ?: []) === []) {
            rmdir($root);
        }
    }

    public function absolute(string $sub = ''): string
    {
        return base_path($this->relative.($sub === '' ? '' : '/'.$sub));
    }

    /** Opciones de destino del generador, apuntando aquí. @return array<string, string> */
    public function destination(): array
    {
        return [
            '--path' => $this->relative.'/Modules',
            '--namespace' => 'Tests\\Fixtures\\Modules',
            '--lang-path' => $this->relative.'/lang',
            '--tests-path' => $this->relative.'/tests',
        ];
    }

    /** @return list<string> ficheros bajo el directorio, relativos a él y ordenados */
    public function files(): array
    {
        return self::filesUnder($this->absolute(), $this->absolute().'/');
    }

    public function remove(): void
    {
        $directory = $this->absolute();
        if (! is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }

    /**
     * Huella del árbol de trabajo donde un generador defectuoso podría escribir: ficheros y su contenido. Dos huellas iguales
     * demuestran que no se creó ni modificó nada (REQ-CORE-900).
     *
     * @return array<string, string> ruta relativa => md5
     */
    public static function treeFingerprint(): array
    {
        $fingerprint = [];
        foreach (['app/Modules', 'lang', 'tests/Fixtures', 'tests/Feature', 'database/migrations', 'bootstrap/cache'] as $directory) {
            foreach (self::filesUnder(base_path($directory), base_path().'/') as $file) {
                $fingerprint[$file] = (string) md5_file(base_path($file));
            }
        }
        ksort($fingerprint);

        return $fingerprint;
    }

    /** @return list<string> */
    private static function filesUnder(string $directory, string $strip): array
    {
        if (! is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = substr($file->getPathname(), strlen($strip));
            }
        }
        sort($files);

        return $files;
    }
}
