<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Audit\AuditExecution;
use App\Support\Organization\OrganizationContext;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Queue\Queue;

/**
 * Estampado de `organization_id` en el payload de TODO trabajo encolado (ADR-002 §7.1, REQ-CORE-042).
 *
 * Se engancha con `Queue::createPayloadUsing()`, que Laravel aplica a jobs, listeners en cola, correos y notificaciones
 * por igual. El valor es el ID interno del contexto vigente o `null` sin contexto (un trabajo de organización encolado
 * así falla al ejecutarse, REQ-CORE-040). La retrollamada es estática y resuelve el contexto del contenedor vigente en
 * cada llamada, porque `createPayloadUsing` es estado del proceso y no debe retener una aplicación concreta.
 *
 * Junto a él, en el primer nivel, el actor y la correlación de quien encola (spec 0.9 DEC-102; ADR-004 §6): solo
 * identificadores, sin datos personales.
 */
final class OrganizationPayload
{
    public const KEY = 'organization_id';

    public const ACTOR_KEY = 'audit_actor_user_id';

    public const REQUEST_KEY = 'audit_request_id';

    /**
     * Se llama en cada arranque de la aplicación: Laravel vacía `createPayloadUsing` entre un test y otro
     * (`Queue::flushState()`), y en producción hay un único arranque por proceso.
     */
    public static function register(): void
    {
        Queue::createPayloadUsing([self::class, 'stamp']);
    }

    /**
     * @param  array<string, mixed>  $payload  el payload en construcción (`data.commandName` es todavía el objeto)
     * @return array{organization_id: int|null, audit_actor_user_id: int|null, audit_request_id: string}
     *
     * @throws QueueContractViolation un trabajo único o de lote, que no sea de plataforma, encolado sin contexto: su
     *                                bloqueo viviría bajo el prefijo `platform:` y su lote no tendría organización (sec B4).
     */
    public static function stamp(string $connection = '', string $queue = '', array $payload = []): array
    {
        $context = Container::getInstance()->make(OrganizationContext::class);

        if (! $context->hasContext() && self::needsContext($payload)) {
            throw QueueContractViolation::unscopedDispatch();
        }

        $execution = Container::getInstance()->make(AuditExecution::class);

        return [
            self::KEY => $context->hasContext() ? $context->organizationId() : null,
            self::ACTOR_KEY => $execution->actorUserId(),
            self::REQUEST_KEY => $execution->requestId(),
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private static function needsContext(array $payload): bool
    {
        $command = $payload['data']['commandName'] ?? null;
        $class = is_object($command) ? $command::class : (is_string($command) ? $command : '');

        if ($class !== '' && in_array($class, (array) config('organizations.platform_jobs', []), true)) {
            return false;
        }

        return $command instanceof ShouldBeUnique || ($payload['data']['batchId'] ?? null) !== null;
    }
}
