<?php

declare(strict_types=1);

namespace Tests\Support\Architecture;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Sondas de módulo en un directorio temporal (spec 0.10 §5.5 y §11.1): módulos de prueba que escribe el propio test, uno
 * válido y uno por cada violación, para dar a cada regla de arquitectura su control positivo. Nada se escribe en
 * `app/Modules` ni en el árbol de trabajo. Cada sonda lleva un espacio de nombres raíz propio y autocargable, para que
 * `arch()` y la reflexión vean sus clases.
 */
final class ModuleProbe
{
    /** @var list<self> */
    private static array $created = [];

    /** @param  list<string>  $languages */
    private function __construct(
        public readonly string $directory,
        public readonly string $namespace,
        private readonly array $languages,
    ) {}

    /** @param  list<string>|null  $languages directorios de idioma que se crean por módulo (por defecto, los del registro) */
    public static function create(?array $languages = null): self
    {
        $suffix = bin2hex(random_bytes(4));
        $directory = sys_get_temp_dir().'/modprobe-'.$suffix;
        mkdir($directory.'/Modules', 0777, true);

        $probe = new self($directory, 'ModProbe'.$suffix, $languages ?? array_values(self::registryLanguages()));
        self::$created[] = $probe;

        /** @var ClassLoader $loader */
        $loader = require base_path('vendor/autoload.php');
        $loader->addPsr4($probe->namespace.'\\', $directory);

        return $probe;
    }

    public static function removeAll(): void
    {
        foreach (self::$created as $probe) {
            $probe->remove();
        }
        self::$created = [];
    }

    public function remove(): void
    {
        if (! is_dir($this->directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    /** @return array<string, string> código BCP-47 => directorio */
    public static function registryLanguages(): array
    {
        return config('locales.languages');
    }

    public function set(): ModuleSet
    {
        return new ModuleSet($this->directory.'/Modules', $this->namespace.'\\Modules', $this->directory.'/lang', $this->directory.'/tests');
    }

    public function namespaceOf(string $module): string
    {
        return $this->namespace.'\\Modules\\'.$module;
    }

    /**
     * Módulo VÁLIDO: proveedor descubrible que implementa `DescribesModule`, descriptor, fichero de idioma en cada idioma y un
     * test. Las opciones lo deterioran (una carencia por sonda).
     *
     * @param  array{code?: string, provider?: bool, describes?: bool, languages?: list<string>, tests?: bool}  $options
     */
    public function module(string $dir, array $options = []): self
    {
        $code = $options['code'] ?? strtoupper($dir);
        $ns = $this->namespaceOf($dir);
        is_dir($this->directory.'/Modules/'.$dir) || mkdir($this->directory.'/Modules/'.$dir, 0777, true);

        if ($options['provider'] ?? true) {
            $implements = ($options['describes'] ?? true) ? ' implements \\App\\Support\\Modules\\DescribesModule' : '';
            $descriptor = ($options['describes'] ?? true) ? <<<PHP

    public function moduleDescriptor(): \\App\\Support\\Modules\\ModuleDescriptor
    {
        return new class implements \\App\\Support\\Modules\\ModuleDescriptor
        {
            public function code(): string { return '{$code}'; }

            public function nameKey(): string { return '{$dir}.name'; }

            public function phase(): int { return 0; }

            public function dependsOn(): array { return []; }

            public function essential(): bool { return true; }

            public function declaredPermissions(): array { return []; }
        };
    }
PHP : '';
            $this->file($dir, "Infrastructure/{$dir}ServiceProvider.php", <<<PHP
<?php

declare(strict_types=1);

namespace {$ns}\\Infrastructure;

final class {$dir}ServiceProvider extends \\Illuminate\\Support\\ServiceProvider{$implements}
{{$descriptor}
}
PHP);
        }

        foreach ($options['languages'] ?? $this->languages as $language) {
            $path = $this->directory.'/lang/'.$language.'/'.strtolower($code).'.php';
            is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
            file_put_contents($path, "<?php\n\nreturn ['name' => 'Módulo ficticio'];\n");
        }

        if ($options['tests'] ?? true) {
            $path = $this->directory.'/tests/'.$dir.'/'.$dir.'ModuleTest.php';
            is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
            file_put_contents($path, "<?php\n\nit('sonda', fn () => expect(true)->toBeTrue());\n");
        }

        return $this;
    }

    /** Escribe un fichero del módulo (ruta relativa a su directorio). */
    public function file(string $dir, string $relative, string $source): self
    {
        $path = $this->directory.'/Modules/'.$dir.'/'.$relative;
        is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
        file_put_contents($path, $source);

        return $this;
    }

    /** Clase de módulo que importa las clases dadas (cada una, con `use`). @param  list<string>  $imports */
    public function usingFile(string $dir, string $relative, array $imports): self
    {
        $class = basename($relative, '.php');
        $namespace = $this->namespaceOf($dir).'\\'.str_replace('/', '\\', dirname($relative));
        $uses = implode("\n", array_map(fn (string $import) => 'use '.$import.';', $imports));

        return $this->file($dir, $relative, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n{$uses}\n\nfinal class {$class} {}\n");
    }

    /** Modelo Eloquent de organización que mapea una tabla. */
    public function model(string $dir, string $relative, string $table): self
    {
        $class = basename($relative, '.php');
        $namespace = $this->namespaceOf($dir).'\\'.str_replace('/', '\\', dirname($relative));

        return $this->file($dir, $relative, <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use App\Support\Organization\OrganizationModel;

final class {$class} extends OrganizationModel
{
    protected \$table = '{$table}';
}
PHP);
    }

    /** Migración del módulo que crea las tablas dadas. @param  list<string>  $tables */
    public function migration(string $dir, string $name, array $tables): self
    {
        $body = implode("\n", array_map(fn (string $table) => "        OrganizationSchema::create('{$table}', 'organizations', []);", $tables));

        return $this->file($dir, "Database/migrations/{$name}.php", "<?php\n\nuse App\\Support\\Database\\OrganizationSchema;\n\nreturn new class {\n    public function up(): void\n    {\n{$body}\n    }\n};\n");
    }
}
