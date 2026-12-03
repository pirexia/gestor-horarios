<?php

declare(strict_types=1);

namespace App\Support\Console;

use App\Support\Database\PlatformConnectionGuard;
use App\Support\Organization\OrganizationResolver;
use App\Support\Organization\OrganizationResolverUnavailable;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Purga a demanda de las colas de UNA organización (ADR-002 §7.7, DEC-37, REQ-CORE-046).
 *
 * Comando de PLATAFORMA: corre con `horarios_platform` y no usa {@see RunsInOrganization} (no hay contexto de organización
 * que fijar). Traduce el `public_id` con {@see OrganizationResolver} y borra de `jobs` y `failed_jobs` las filas cuyo
 * `organization_id` de PRIMER nivel del payload es igual al ID interno: comparación de valor, nunca de subcadena (el
 * filtro `like` solo acota candidatas; la decisión la toma la igualdad exacta). `job_batches` no lleva organización y
 * se queda para la poda. La salida y el registro llevan solo contadores y `event.category`, nunca payloads. La
 * auditoría llega con el 0.9.
 */
final class PurgeOrganizationQueue extends Command
{
    public const CATEGORY = 'queue.purge.organization';

    private const TABLES = ['jobs', 'failed_jobs'];

    protected $signature = 'organizations:purge-queue {--organization= : public_id de la organización} {--force : no pedir confirmación en producción}';

    protected $description = 'Borra los trabajos pendientes y fallidos de una organización (comando de plataforma).';

    public function handle(OrganizationResolver $resolver, DatabaseManager $db): int
    {
        $publicId = $this->option('organization');

        if (! is_string($publicId) || $publicId === '') {
            $this->components->error(__('organizations.console.option_required'));

            return self::FAILURE;
        }

        if (! Str::isUlid($publicId)) {
            $this->components->error(__('organizations.console.invalid_format'));

            return self::FAILURE;
        }

        try {
            $organizationId = $resolver->resolve($publicId);
        } catch (OrganizationResolverUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($organizationId === null) {
            $this->components->error(__('organizations.console.not_found'));

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->option('force') && ! $this->confirm(__('organizations.queue.confirm'))) {
            $this->components->warn(__('organizations.queue.cancelled'));

            return self::FAILURE;
        }

        $platform = $db->connection(PlatformConnectionGuard::CONNECTION);
        $deleted = [];
        foreach (self::TABLES as $table) {
            $deleted[$table] = $this->purge($platform, $table, $organizationId);
        }

        Log::info(self::CATEGORY, ['event.category' => self::CATEGORY, 'jobs' => $deleted['jobs'], 'failed_jobs' => $deleted['failed_jobs']]);
        $this->components->info(__('organizations.queue.purged', ['jobs' => $deleted['jobs'], 'failed_jobs' => $deleted['failed_jobs']]));

        return self::SUCCESS;
    }

    private function purge(ConnectionInterface $platform, string $table, int $organizationId): int
    {
        $ids = [];
        $platform->table($table)
            ->where('payload', 'like', '%"organization_id":'.$organizationId.'%')
            ->select(['id', 'payload'])
            ->orderBy('id')
            ->each(function (object $row) use (&$ids, $organizationId): void {
                $payload = json_decode((string) $row->payload, true);
                if (is_array($payload) && ($payload['organization_id'] ?? null) === $organizationId) {
                    $ids[] = (int) $row->id;
                }
            }, 500);

        $deleted = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $deleted += $platform->table($table)->whereIn('id', $chunk)->delete();
        }

        return $deleted;
    }
}
