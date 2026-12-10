<?php

declare(strict_types=1);

namespace App\Support\Console;

use App\Support\Audit\PlatformAuditRecorder;
use App\Support\Audit\PlatformAuditUnavailable;
use App\Support\Database\PlatformConnectionGuard;
use App\Support\Organization\OrganizationResolver;
use App\Support\Organization\OrganizationResolverUnavailable;
use DateTimeImmutable;
use DateTimeZone;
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
 * `organization_id` de PRIMER nivel del payload es igual al ID interno: comparación de valor entera (`===`), nunca de
 * subcadena. SIN prefiltro SQL (#57): se recorren TODAS las filas y se decide con `json_decode` en PHP, porque un `like`
 * dejaba sin purgar un payload no compacto, y esta es la ruta de la supresión RGPD. Tampoco se usa `::jsonb` (un `\u0000`
 * rompería toda la sentencia). Los payloads que no son JSON o no llevan `organization_id` entero se IGNORAN y se cuentan
 * como «no atribuibles»: la purga solo cubre lo estampado con la organización (el contrato de jobs lo garantiza para lo
 * nuevo). `job_batches` no lleva organización y
 * se queda para la poda. Los trabajos ya reservados por un worker se OMITEN salvo `--include-reserved` (la spec no
 * lo dice: decisión de seguridad; la salida cuenta cuántos se omitieron). Confirmación siempre, salvo `--force`; el registro lleva el
 * actor (usuario del SO, host e instante). La salida y el registro llevan solo contadores y `event.category`, nunca payloads.
 *
 * Rastro de plataforma (0.9, REQ-CORE-093, DEC-115): ANTES de borrar se inserta y CONFIRMA `queue.purge_started` en
 * `platform_audit_logs` (organización afectada y opciones); si no se puede, el comando termina con código distinto de cero
 * SIN borrar. Al terminar, `queue.purge_finished` con los contadores; si esa fila falla, el comando termina con código
 * distinto de cero (lo borrado no se deshace). Si falla a mitad, queda la de inicio sin la de fin. Sin dependencia del
 * estado de la organización. El registro estructurado `queue.purge.organization` se mantiene.
 */
final class PurgeOrganizationQueue extends Command
{
    public const CATEGORY = 'queue.purge.organization';

    private const TABLES = ['jobs', 'failed_jobs'];

    protected $signature = 'organizations:purge-queue {--organization= : public_id de la organización} {--force : no pedir confirmación} {--include-reserved : borrar también los trabajos ya reservados por un worker}';

    protected $description = 'Borra los trabajos pendientes y fallidos de una organización (comando de plataforma).';

    public function handle(OrganizationResolver $resolver, DatabaseManager $db, PlatformAuditRecorder $audit): int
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

        // Operación destructiva: confirmación SIEMPRE, salvo --force (sin interacción, la respuesta por defecto es «no»).
        if (! $this->option('force') && ! $this->confirm(__('organizations.queue.confirm'))) {
            $this->components->warn(__('organizations.queue.cancelled'));

            return self::FAILURE;
        }

        $includeReserved = (bool) $this->option('include-reserved');

        // La fila de inicio se confirma ANTES del primer borrado; sin ella no se borra nada (REQ-CORE-093).
        try {
            $audit->recordConfirmed('queue.purge_started', $organizationId, ['include_reserved' => $includeReserved]);
        } catch (PlatformAuditUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $platform = $db->connection(PlatformConnectionGuard::CONNECTION);
        $deleted = [];
        $reserved = 0;
        $unattributable = 0;
        foreach (self::TABLES as $table) {
            [$deleted[$table], $skipped, $unknown] = $this->purge($platform, $table, $organizationId, $includeReserved);
            $reserved += $skipped;
            $unattributable += $unknown;
        }

        $finished = true;
        try {
            $audit->recordConfirmed('queue.purge_finished', $organizationId, [
                'jobs_deleted' => $deleted['jobs'],
                'failed_jobs_deleted' => $deleted['failed_jobs'],
                'reserved_skipped' => $reserved,
                'unattributable' => $unattributable,
                'include_reserved' => $includeReserved,
            ]);
        } catch (PlatformAuditUnavailable) {
            $finished = false;
        }

        // Registro estructurado del actor: usuario del SO, host e instante, y solo contadores.
        Log::info(self::CATEGORY, [
            'event.category' => self::CATEGORY,
            'jobs' => $deleted['jobs'],
            'failed_jobs' => $deleted['failed_jobs'],
            'reserved_skipped' => $reserved,
            'unattributable' => $unattributable,
            'include_reserved' => $includeReserved,
            'os_user' => PlatformAuditRecorder::osUser(),
            'host' => PlatformAuditRecorder::host(),
            'at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
        ]);
        $this->components->info(__('organizations.queue.purged', ['jobs' => $deleted['jobs'], 'failed_jobs' => $deleted['failed_jobs']]));
        if ($reserved > 0) {
            $this->components->warn(__('organizations.queue.reserved_skipped', ['count' => $reserved]));
        }
        if ($unattributable > 0) {
            $this->components->warn(__('organizations.queue.unattributable', ['count' => $unattributable]));
        }

        if (! $finished) {
            $this->components->error(PlatformAuditUnavailable::atFinish()->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array{int, int, int} [borradas, reservadas omitidas, no atribuibles] */
    private function purge(ConnectionInterface $platform, string $table, int $organizationId, bool $includeReserved): array
    {
        $ids = [];
        $skipped = 0;
        $unattributable = 0;
        // Una sola pasada por clave (`id > último`) sobre TODAS las filas: sin prefiltro (#57) y sin coste cuadrático. El
        // `statement_timeout` de plataforma (15 min) acota cada consulta. Los trabajos reservados (en manos de un worker)
        // solo se borran con --include-reserved. `failed_jobs` no los tiene.
        $reservable = $table === 'jobs';
        $platform->table($table)
            ->select($reservable ? ['id', 'payload', 'reserved_at'] : ['id', 'payload'])
            ->chunkById(500, function ($rows) use (&$ids, &$skipped, &$unattributable, $organizationId, $reservable, $includeReserved): void {
                foreach ($rows as $row) {
                    $payload = json_decode((string) $row->payload, true);
                    $owner = is_array($payload) ? ($payload['organization_id'] ?? null) : null;
                    if (! is_int($owner)) {
                        $unattributable++;   // no JSON, sin organization_id o no entero: no se puede atribuir

                        continue;
                    }
                    if ($owner !== $organizationId) {
                        continue;
                    }
                    if ($reservable && $row->reserved_at !== null && ! $includeReserved) {
                        $skipped++;

                        continue;
                    }
                    $ids[] = (int) $row->id;
                }
            }, 'id');

        $deleted = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $deleted += $platform->table($table)->whereIn('id', $chunk)->delete();
        }

        return [$deleted, $skipped, $unattributable];
    }
}
