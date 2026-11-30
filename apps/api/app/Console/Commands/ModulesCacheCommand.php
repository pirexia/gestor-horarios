<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Modules\ModuleLoader;
use Illuminate\Console\Command;

class ModulesCacheCommand extends Command
{
    protected $signature = 'modules:cache';

    protected $description = 'Guarda en caché la lista de proveedores de módulos';

    public function handle(): int
    {
        $path = $this->laravel->bootstrapPath('cache/modules.php');
        $providers = ModuleLoader::discover($this->laravel->path('Modules'), 'App\\Modules');

        file_put_contents($path, '<?php return '.var_export($providers, true).';'.PHP_EOL);

        $this->components->info(count($providers).' proveedores de módulos en caché.');

        return self::SUCCESS;
    }
}
