<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Queue\OrganizationJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Job único de prueba (REQ-CORE-017): el mismo identificador lógico en A y en B no choca; en una misma organización, sí. */
final class ProbeUniqueJob implements OrganizationJob, ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $uniqueFor = 120;

    public function uniqueId(): string
    {
        return 'generar-cuadrante';
    }

    public function handle(): void {}
}
