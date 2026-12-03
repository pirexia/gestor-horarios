<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Organization\ActiveOrganizations;
use App\Support\Organization\ActiveOrganizationsUnavailable;
use App\Support\Organization\OrganizationContext;
use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reparto de una tarea programada por organización (ADR-002 §6.2, DEC-36, REQ-CORE-010 y 019).
 *
 * Corre en el proceso del planificador (con credenciales de plataforma): enumera con {@see ActiveOrganizations} y
 * despacha UN job por organización DENTRO de `runFor()` de esa organización, de modo que el estampado lleva su
 * `organization_id` y la inserción en `jobs` se confirma con esa transacción. No lee datos de organización en línea:
 * el trabajo lo hace el worker con `horarios_app`. Un fallo al despachar a una organización no impide el reparto a las
 * demás: se registra (sin datos) y se lanza al final.
 */
final class OrganizationDispatcher
{
    public const FAILED_CATEGORY = 'queue.dispatch.organization_failed';

    public function __construct(
        private readonly ActiveOrganizations $organizations,
        private readonly OrganizationContext $context,
        private readonly Dispatcher $bus,
    ) {}

    /**
     * @param  Closure(): object  $makeJob  construye el job de una organización; se invoca con su contexto fijado
     * @return int número de organizaciones a las que se despachó
     *
     * @throws ActiveOrganizationsUnavailable
     * @throws OrganizationDispatchFailed
     */
    public function dispatchForEach(Closure $makeJob): int
    {
        $dispatched = 0;
        $failures = 0;

        foreach ($this->organizations->ids() as $organizationId) {
            try {
                $this->context->runFor($organizationId, function () use ($makeJob): void {
                    $this->bus->dispatch($makeJob());
                });
                $dispatched++;
            } catch (Throwable $e) {
                $failures++;
                // Nunca el mensaje (en una QueryException lleva valores de la fila): clase y, si es de base de datos, SQLSTATE.
                $context = ['event.category' => self::FAILED_CATEGORY, 'organization_id' => $organizationId, 'exception' => $e::class];
                if ($e instanceof QueryException) {
                    $context['sqlstate'] = (string) $e->getCode();
                }
                Log::error(self::FAILED_CATEGORY, $context);
            }
        }

        if ($failures > 0) {
            throw OrganizationDispatchFailed::make($failures, $dispatched);
        }

        return $dispatched;
    }
}
