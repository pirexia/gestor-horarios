<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Queue\OrganizationJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Tests\Fixtures\Models\ProbeParent;

/**
 * Job construido a partir de una fila con el centinela (REQ-CORE-012): solo guarda el ID, nunca el valor. Con `$fail`
 * falla definitivamente, para comprobar también `failed_jobs.payload`.
 */
final class ProbeNoteJob implements OrganizationJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public readonly int $parentId;

    public function __construct(ProbeParent $parent, public readonly bool $fail = false)
    {
        $this->parentId = (int) $parent->getKey();
    }

    public function handle(): void
    {
        if ($this->fail) {
            throw new RuntimeException('fallo definitivo de prueba');
        }

        ProbeParent::query()->findOrFail($this->parentId);
    }
}
