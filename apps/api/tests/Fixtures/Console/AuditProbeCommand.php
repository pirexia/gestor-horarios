<?php

declare(strict_types=1);

namespace Tests\Fixtures\Console;

use App\Support\Console\RunsInOrganization;
use Illuminate\Console\Command;
use Tests\Fixtures\Modules\Auditoria\Models\AuditItem;

/** Comando de prueba que escribe un auditable en su organización (REQ-CORE-089; solo tests). */
final class AuditProbeCommand extends Command
{
    use RunsInOrganization;

    protected $signature = 'probe:audit {--organization= : public_id de la organización}';

    protected $description = 'Comando de prueba de la auditoría (solo tests).';

    public function handle(): int
    {
        return $this->inOrganization(function (): void {
            AuditItem::query()->create(['name' => 'Creado por un comando']);
        });
    }
}
