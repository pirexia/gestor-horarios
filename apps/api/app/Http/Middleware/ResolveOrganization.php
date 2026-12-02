<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Organization\OrganizationContext;
use App\Support\Organization\RequestOrganizationResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fija la organización de la petición y envuelve el resto en `runFor()`: una transacción por petición
 * (ADR-002 §6.2, REQ-CORE-051). Sin organización resuelta, 401 sin ejecutar nada (REQ-CORE-052).
 * La reverificación del usuario en la organización llega con el 1.2.
 */
final class ResolveOrganization
{
    public function __construct(
        private readonly RequestOrganizationResolver $resolver,
        private readonly OrganizationContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $organizationId = $this->resolver->resolve($request);

        if ($organizationId === null) {
            abort(401);
        }

        return $this->context->runFor($organizationId, static fn (): Response => $next($request));
    }
}
