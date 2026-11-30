<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ModulesClearCommand extends Command
{
    protected $signature = 'modules:clear';

    protected $description = 'Borra la caché de proveedores de módulos';

    public function handle(): int
    {
        @unlink($this->laravel->bootstrapPath('cache/modules.php'));

        $this->components->info('Caché de módulos borrada.');

        return self::SUCCESS;
    }
}
