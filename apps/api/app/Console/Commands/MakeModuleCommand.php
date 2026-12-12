<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Modules\Generator\GeneratedFile;
use App\Support\Modules\Generator\InvalidModuleRequest;
use App\Support\Modules\Generator\ModuleGenerator;
use App\Support\Modules\Generator\ModuleInventory;
use App\Support\Modules\Generator\ModuleRequestFactory;
use App\Support\Time\Clock;
use Illuminate\Console\Command;
use Throwable;

/**
 * Generador de módulos (spec 0.10 §5.1, REQ-CORE-900; DEC-129 a 148). Herramienta de DESARROLLO: solo en `local` y `testing`.
 * Valida todo antes de escribir el primer fichero y nunca sobrescribe. `--dry-run` lista lo que crearía.
 */
class MakeModuleCommand extends Command
{
    protected $signature = 'make:module
        {code : Código del módulo (2 a 8 letras mayúsculas)}
        {--name= : Nombre del módulo en es-ES}
        {--phase= : Fase del plan en que nace el módulo}
        {--depends-on= : Códigos de los módulos de que depende, separados por comas}
        {--essential : Módulo esencial (no se desactiva por organización)}
        {--entity= : Entidad inicial (PascalCase); exige --table y --alias}
        {--table= : Tabla de la entidad inicial}
        {--alias= : Alias de auditoría de la entidad inicial}
        {--dry-run : Lista los ficheros que crearía sin escribir nada}
        {--timestamp= : Prefijo AAAA_MM_DD_HHMMSS de la migración (por defecto, el reloj en UTC)}
        {--path=app/Modules : Raíz de los módulos (fuera del valor por defecto, solo bajo tests/Fixtures/)}
        {--namespace=App\\Modules : Espacio de nombres de esa raíz (Tests\\Fixtures\\Modules con un destino de tests/Fixtures/)}
        {--lang-path=lang : Raíz de los ficheros de idioma (fuera del valor por defecto, solo bajo tests/Fixtures/)}
        {--tests-path=tests/Feature : Raíz de los tests de módulo (fuera del valor por defecto, solo bajo tests/Fixtures/)}';

    protected $description = 'Genera un módulo con su proveedor, descriptor, rutas, idiomas, tests y, opcionalmente, una entidad con RLS (solo local y testing)';

    public function handle(ModuleGenerator $generator, ModuleInventory $inventory, Clock $clock): int
    {
        if (! $this->laravel->environment(['local', 'testing'])) {
            $this->components->error(__('make_module.environment_forbidden', ['env' => $this->laravel->environment()]));

            return self::FAILURE;
        }

        $basePath = $this->laravel->basePath();
        $factory = new ModuleRequestFactory($inventory, $clock, $basePath);

        try {
            $request = $factory->make([
                'code' => (string) $this->argument('code'),
                'name' => $this->stringOption('name'),
                'phase' => $this->option('phase'),
                'depends_on' => $this->stringOption('depends-on'),
                'essential' => (bool) $this->option('essential'),
                'entity' => $this->stringOption('entity'),
                'table' => $this->stringOption('table'),
                'alias' => $this->stringOption('alias'),
                'timestamp' => $this->stringOption('timestamp'),
                'path' => (string) $this->option('path'),
                'namespace' => (string) $this->option('namespace'),
                'lang_path' => (string) $this->option('lang-path'),
                'tests_path' => (string) $this->option('tests-path'),
            ], array_values((array) config('locales.languages')));
        } catch (InvalidModuleRequest $e) {
            return $this->reject($e->messages);
        }

        $files = $generator->files($request);

        // Nunca sobrescribe: ningún fichero previsto puede existir ya.
        $clashes = array_values(array_filter($files, static fn (GeneratedFile $file): bool => file_exists($file->path)));
        if ($clashes !== []) {
            return $this->reject(array_map(
                fn (GeneratedFile $file): string => __('make_module.errors.file_exists', ['path' => $factory->relative($file->path)]),
                $clashes,
            ));
        }

        if ($this->option('dry-run')) {
            $this->line(__('make_module.dry_run', ['count' => count($files)]));
            $this->listFiles($files, $factory);

            return self::SUCCESS;
        }

        $written = [];
        foreach ($files as $file) {
            try {
                $directory = dirname($file->path);
                if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
                    throw new \RuntimeException('mkdir');
                }
                if (file_put_contents($file->path, $file->content, LOCK_EX) === false) {
                    throw new \RuntimeException('write');
                }
            } catch (Throwable $e) {
                $this->components->error(__('make_module.write_failed', ['path' => $factory->relative($file->path), 'reason' => $e->getMessage()]));
                $this->listFiles($written, $factory);

                return self::FAILURE;
            }
            $written[] = $file;
        }

        $this->components->info(__('make_module.created', ['code' => $request->code, 'count' => count($written)]));
        $this->listFiles($written, $factory);

        if (is_file($this->laravel->bootstrapPath('cache/modules.php'))) {
            $this->components->warn(__('make_module.cache_warning'));
        }
        $this->line(__('make_module.next_steps', ['code' => $request->code]));

        return self::SUCCESS;
    }

    /** @param  list<string>  $messages */
    private function reject(array $messages): int
    {
        foreach ($messages as $message) {
            $this->components->error($message);
        }
        $this->line(__('make_module.validation_failed', ['count' => count($messages)]));

        return self::FAILURE;
    }

    /** @param  list<GeneratedFile>  $files */
    private function listFiles(array $files, ModuleRequestFactory $factory): void
    {
        foreach ($files as $file) {
            $this->line(__('make_module.file', ['path' => $factory->relative($file->path)]));
        }
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) ? $value : null;
    }
}
