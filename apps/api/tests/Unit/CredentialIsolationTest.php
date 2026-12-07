<?php

// Paso 0.7 · REQ-CORE-031 (INV-001, INV-015): el código de la aplicación no abre conexiones propias ni toca las
// credenciales de owner o platform. Solo `config/` las lee y solo `App\Support\Database` resuelve la de plataforma.

const FORBIDDEN_TOKENS = ['PDO(', 'DB::build', 'connectUsing', 'pgsql_platform', 'DB_PLATFORM_', 'DB_OWNER_', 'pgsql_resolver', 'DB_RESOLVER_'];

/**
 * @param  list<string>  $directories
 * @param  list<string>  $allowedPrefixes  rutas (relativas a $root) exentas
 * @return list<string> «fichero: token»
 */
function forbiddenConnectionUses(string $root, array $directories, array $allowedPrefixes): array
{
    $found = [];
    foreach ($directories as $directory) {
        if (! is_dir("{$root}/{$directory}")) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = ltrim(substr($file->getPathname(), strlen($root)), '/');
            foreach ($allowedPrefixes as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    continue 2;
                }
            }
            $content = (string) file_get_contents($file->getPathname());
            foreach (FORBIDDEN_TOKENS as $token) {
                if (str_contains($content, $token)) {
                    $found[] = "{$relative}: {$token}";
                }
            }
        }
    }

    return $found;
}

it('REQ-CORE-031 · app, routes y bootstrap no abren conexiones propias ni usan credenciales de owner o platform fuera de App\Support\Database', function () {
    expect(forbiddenConnectionUses(dirname(__DIR__, 2), ['app', 'routes', 'bootstrap'], ['app/Support/Database/']))->toBe([]);
});

it('REQ-CORE-031 · el detector encuentra cada uso prohibido', function () {
    $dir = sys_get_temp_dir().'/credenciales-'.bin2hex(random_bytes(4));
    mkdir("{$dir}/app/Modules", 0777, true);
    foreach (FORBIDDEN_TOKENS as $i => $token) {
        file_put_contents("{$dir}/app/Modules/Uso{$i}.php", "<?php // {$token}\n");
    }
    mkdir("{$dir}/app/Support/Database", 0777, true);
    file_put_contents("{$dir}/app/Support/Database/Permitido.php", "<?php // pgsql_platform\n");

    try {
        expect(forbiddenConnectionUses($dir, ['app'], ['app/Support/Database/']))->toHaveCount(count(FORBIDDEN_TOKENS));
    } finally {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }
});
