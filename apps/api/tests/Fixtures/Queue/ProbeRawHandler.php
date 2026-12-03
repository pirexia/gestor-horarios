<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use Illuminate\Contracts\Queue\Job;

/** Manejador ajeno al de la cola de Laravel, para encolar «en crudo» (REQ-CORE-040). Si se ejecuta, lo anota. */
final class ProbeRawHandler
{
    /** @param array<string, mixed> $data */
    public function fire(Job $job, array $data): void
    {
        ProbeJobLog::$runs[] = ['mode' => 'raw', 'organization' => null];
        $job->delete();
    }
}
