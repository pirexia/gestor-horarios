<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Organization\OrganizationContext;
use Illuminate\Container\Container;
use Illuminate\Queue\Queue;

/**
 * Estampado de `organization_id` en el payload de TODO trabajo encolado (ADR-002 §7.1, REQ-CORE-042).
 *
 * Se engancha con `Queue::createPayloadUsing()`, que Laravel aplica a jobs, listeners en cola, correos y notificaciones
 * por igual. El valor es el ID interno del contexto vigente o `null` sin contexto (un trabajo de organización encolado
 * así falla al ejecutarse, REQ-CORE-040). La retrollamada es estática y resuelve el contexto del contenedor vigente en
 * cada llamada, porque `createPayloadUsing` es estado del proceso y no debe retener una aplicación concreta.
 */
final class OrganizationPayload
{
    public const KEY = 'organization_id';

    /**
     * Se llama en cada arranque de la aplicación: Laravel vacía `createPayloadUsing` entre un test y otro
     * (`Queue::flushState()`), y en producción hay un único arranque por proceso.
     */
    public static function register(): void
    {
        Queue::createPayloadUsing([self::class, 'stamp']);
    }

    /** @return array{organization_id: int|null} */
    public static function stamp(): array
    {
        $context = Container::getInstance()->make(OrganizationContext::class);

        return [self::KEY => $context->hasContext() ? $context->organizationId() : null];
    }
}
