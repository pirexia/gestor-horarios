<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * «No encontrado» por identificador (spec 0.9 §5.5, DEC-113; REQ-CORE-092). Se renderiza como cualquier 404, sin mensaje:
 * ni la clase del modelo ni el identificador llegan al cuerpo. Su rastro es SOLO el evento de seguridad (D-34), sin fila
 * en `audit_logs`. Organización y actor se fijan al lanzarse, con el contexto todavía abierto.
 */
final class ResourceNotFound extends NotFoundHttpException
{
    public const CATEGORY = 'security.resource_not_found';

    public function __construct(
        public readonly int $organizationId,
        public readonly ?int $actorUserId,
        public readonly string $resource,
        public readonly ?string $publicId,
    ) {
        parent::__construct('');
    }

    /** Un identificador mal formado no se registra: es texto libre del cliente. */
    public function logSecurityEvent(): void
    {
        Log::warning(self::CATEGORY, [
            'event.category' => self::CATEGORY,
            'organization_id' => $this->organizationId,
            'actor_user_id' => $this->actorUserId,
            'resource' => $this->resource,
        ] + ($this->publicId === null ? ['malformed' => true] : ['public_id' => $this->publicId]));
    }
}
