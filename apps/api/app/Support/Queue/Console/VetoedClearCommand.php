<?php

declare(strict_types=1);

namespace App\Support\Queue\Console;

use Illuminate\Queue\Console\ClearCommand;

/**
 * `queue:clear` vetado (REQ-CORE-093, DEC-115; ADR-004 §10): borra TODOS los trabajos de una cola, de todas las
 * organizaciones, sin dejar rastro de plataforma. Se sustituye por la purga por organización, que sí se audita.
 */
final class VetoedClearCommand extends ClearCommand
{
    public function handle(): int
    {
        $this->components->error(__('audit.console.queue_command_vetoed', ['command' => 'queue:clear', 'alternative' => 'organizations:purge-queue']));

        return self::FAILURE;
    }
}
