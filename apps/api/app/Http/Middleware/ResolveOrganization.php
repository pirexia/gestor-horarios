<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Audit\AuditExecution;
use App\Support\Audit\SensitiveReadNotCommitted;
use App\Support\Http\RequestFailure;
use App\Support\Http\RolledBackResponse;
use App\Support\Organization\OrganizationContext;
use App\Support\Organization\RequestOrganizationResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fija la organización de la petición y envuelve el resto en `runFor()`: una transacción por petición
 * (ADR-002 §6.2, REQ-CORE-051). Sin organización resuelta, 401 sin ejecutar nada (REQ-CORE-052).
 * La reverificación del usuario en la organización llega con el 1.2.
 *
 * La transacción se revierte, con la respuesta intacta, si la petición falló ({@see RequestFailure}, issue #96); con
 * ella desaparecen sus escrituras, su auditoría y los trabajos que encoló. Lo que deba persistir en una petición que
 * falla no puede escribirse dentro de ella.
 *
 * La respuesta sale después de confirmar. Si una petición revertida responde con un 2xx o 3xx (`HttpResponseException`) y
 * no leyó nada sensible, la respuesta no cambia pero se registra un `critical` estructurado, sin datos. Si la petición
 * registró una lectura sensible, la respuesta de éxito se descarta: el dato no sale sin su fila `read` (REQ-CORE-091).
 */
final class ResolveOrganization
{
    public const ROLLED_BACK_SUCCESS_CATEGORY = 'audit.success_response_rolled_back';

    public function __construct(
        private readonly RequestOrganizationResolver $resolver,
        private readonly OrganizationContext $context,
        private readonly AuditExecution $execution,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $organizationId = $this->resolver->resolve($request);

        if ($organizationId === null) {
            abort(401);
        }

        try {
            return $this->context->runFor($organizationId, static function () use ($request, $next): Response {
                $response = $next($request);

                if (RequestFailure::happened($request, $response)) {
                    throw new RolledBackResponse($response);
                }

                return $response;
            });
        } catch (RolledBackResponse $rolledBack) {
            if ($rolledBack->response->getStatusCode() < 400) {
                if ($this->execution->performedReads()) {
                    throw new SensitiveReadNotCommitted;
                }

                // Una respuesta de éxito para una petición cuyas escrituras, auditoría y trabajos se han revertido: sin lectura
                // sensible no se cambia el estado (nada salió sin su fila), pero el cliente cree que se guardó. Solo estructura.
                Log::critical(self::ROLLED_BACK_SUCCESS_CATEGORY, ['event.category' => self::ROLLED_BACK_SUCCESS_CATEGORY]);
            }

            return $rolledBack->response;
        }
    }
}
