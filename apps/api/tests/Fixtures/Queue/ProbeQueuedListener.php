<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Queue\OrganizationJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;

/** Listener en cola de prueba: siempre de organización (viaja en `CallQueuedListener`). */
final class ProbeQueuedListener implements OrganizationJob, ShouldQueue
{
    use InteractsWithQueue;

    public function handle(ProbeEvent $event): void {}
}
