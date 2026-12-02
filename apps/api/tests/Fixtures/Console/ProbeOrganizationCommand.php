<?php

declare(strict_types=1);

namespace Tests\Fixtures\Console;

use App\Support\Console\RunsInOrganization;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\ProbeParent;

/** Comando de prueba de organización (spec §10): lista los centinelas de su organización y, con --write, inserta una fila. */
final class ProbeOrganizationCommand extends Command
{
    use RunsInOrganization;

    protected $signature = 'probe:organization {--organization= : public_id de la organización} {--write= : código de una fila a crear}';

    protected $description = 'Comando de prueba del aislamiento por organización (solo tests).';

    public function handle(): int
    {
        return $this->inOrganization(function (): void {
            $write = $this->option('write');
            if (is_string($write) && $write !== '') {
                ProbeParent::query()->create(['public_id' => (string) Str::ulid(), 'code' => $write, 'secret_note' => 'escrita por el comando']);
            }

            foreach (ProbeParent::query()->orderBy('id')->get() as $parent) {
                $this->line($parent->code.'|'.$parent->secret_note);
            }
        });
    }
}
