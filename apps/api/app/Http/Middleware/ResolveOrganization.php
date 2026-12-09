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
 * La respuesta sale después de confirmar. Si se revierte una petición que registró una lectura sensible y su respuesta
 * era de éxito, se descarta: el dato no sale sin su fila `read` (REQ-CORE-091).
 */
final class ResolveOrganization
{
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
            if ($rolledBack->response->getStatusCode() < 400 && $this->execution->performedReads()) {
                throw new SensitiveReadNotCommitted;
            }

            return $rolledBack->response;
        }
    }
}
