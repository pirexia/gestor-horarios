<?php

declare(strict_types=1);

namespace App\Support\Queue\Console;

use Illuminate\Queue\Console\RetryBatchCommand;

/**
 * `queue:retry-batch` vetado (REQ-CORE-093, DEC-115; ADR-004 §10): reencola en bloque los fallos de un lote, sea de la
 * organización que sea, sin rastro de plataforma. Se reintenta con `queue:retry`, que sí se audita.
 */
final class VetoedRetryBatchCommand extends RetryBatchCommand
{
    public function handle(): int
    {
        $this->components->error(__('audit.console.queue_command_vetoed', ['command' => 'queue:retry-batch', 'alternative' => 'queue:retry']));

        return self::FAILURE;
    }
}
