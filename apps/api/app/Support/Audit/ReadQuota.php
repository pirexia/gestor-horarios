<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Log;

/**
 * Cupo de lecturas sensibles por usuario y organización (spec 0.9 §5.4.4, DEC-114; ADR-004 §8; REQ-CORE-091), sobre la
 * caché con prefijo de organización. Cuenta primero y compara después: dos peticiones simultáneas no pasan las dos con
 * el último hueco.
 *
 * Solo es fiable con `CACHE_STORE=redis` (SYSADMIN.md): con el almacén `database` el contador comparte la transacción de la
 * petición y un rollback (el 429 lo provoca siempre) lo deshace, con lo que el cupo no limitaría nada.
 *
 * El exceso queda SOLO en el registro estructurado: el 429 revierte la transacción de la petición.
 */
final class ReadQuota
{
    public const EXCEEDED_CATEGORY = 'audit.read_quota_exceeded';

    private const WINDOW_SECONDS = 60;

    public function __construct(private readonly RateLimiter $limiter) {}

    /** @throws ReadQuotaExceeded */
    public function consume(int $organizationId, int $actorUserId, string $resource): void
    {
        $limit = max(1, (int) config('audit.read_quota_per_minute'));
        // La organización va también en la clave: el prefijo solo lo ponen los almacenes `redis` y `database`.
        $key = "audit-read:o{$organizationId}:u{$actorUserId}";

        if ($this->limiter->hit($key, self::WINDOW_SECONDS) <= $limit) {
            return;
        }

        // Sin identificadores de lo que se quería leer.
        Log::warning(self::EXCEEDED_CATEGORY, [
            'event.category' => self::EXCEEDED_CATEGORY,
            'organization_id' => $organizationId,
            'actor_user_id' => $actorUserId,
            'resource' => $resource,
        ]);

        throw new ReadQuotaExceeded(max(1, $this->limiter->availableIn($key)));
    }
}
