<?php

declare(strict_types=1);

namespace App\Support\Console;

use App\Support\Database\DeploymentGuard;
use App\Support\Database\DeploymentGuardFailed;
use App\Support\Database\DeploymentProcess;
use Illuminate\Console\Command;

/**
 * Guarda de entorno de despliegue antes del proceso principal del contenedor (spec 0.12 §6.6, REQ-CORE-931 y 932).
 * La ejecuta el *entrypoint* de la imagen con la orden que arrancará (`deployment:guard -- frankenphp php-server …`): el
 * tipo de proceso se deduce de ella. Sale con 1 y registra los NOMBRES de las condiciones (nunca valores) si falla; con
 * `APP_ENV` `local` o `testing` no hace nada.
 */
final class DeploymentGuardCommand extends Command
{
    protected $signature = 'deployment:guard {process?* : Orden que arrancará el contenedor}';

    protected $description = 'Comprueba el entorno de despliegue antes de arrancar el proceso (REQ-CORE-931)';

    public function handle(): int
    {
        if (! DeploymentGuard::applies(DeploymentGuard::resolveEnvironment($this->laravel->environment()))) {
            return self::SUCCESS;
        }

        /** @var list<string> $command */
        $command = array_values(array_map('strval', (array) $this->argument('process')));

        try {
            DeploymentGuard::assert($this->laravel->make('config'), DeploymentProcess::fromCommand($command), DeploymentGuard::processEnvironment());
        } catch (DeploymentGuardFailed) {
            return self::FAILURE;   // el evento con los nombres ya se ha registrado
        }

        return self::SUCCESS;
    }
}
