<?php

declare(strict_types=1);

namespace Tests\Fixtures\Queue;

use App\Support\Queue\OrganizationJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;
use Throwable;

/**
 * Job de organización que escribe un auditable (REQ-CORE-087 y 089; solo tests). Con `$fail`, lanza y es `failed()` quien
 * escribe.
 */
final class AuditProbeJob implements OrganizationJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 60;

    public function __construct(public readonly bool $fail = false) {}

    public function handle(): void
    {
        if ($this->fail) {
            throw new RuntimeException('fallo de prueba');
        }

        AuditItem::query()->create(['name' => 'Creado por un trabajo']);
    }

    public function failed(Throwable $exception): void
    {
        if ($this->fail) {
            AuditItem::query()->create(['name' => 'Creado por failed()']);
        }
    }
}
