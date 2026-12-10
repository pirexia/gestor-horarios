<?php

declare(strict_types=1);

namespace App\Support\Http;

use App\Support\Audit\AuditExecution;
use App\Support\Organization\OrganizationContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * «No encontrado» por identificador (spec 0.9 §5.5, DEC-113; REQ-CORE-092). Se renderiza como cualquier 404, sin mensaje:
 * ni la clase del modelo ni el identificador llegan al cuerpo. Su rastro es SOLO el evento de seguridad (D-34), sin fila
 * en `audit_logs`. Organización y actor se fijan al lanzarse, con el contexto todavía abierto.
 *
 * Red de seguridad (issue #99): un {@see ModelNotFoundException} que llega al manejador (`firstOrFail()`, vinculación
 * implícita...) se sustituye por esta excepción con {@see self::fromModelNotFound()}, de modo que el cuerpo y las cabeceras
 * son los mismos y ni la clase del modelo ni un identificador llegan al cliente.
 */
final class ResourceNotFound extends NotFoundHttpException
{
    public const CATEGORY = 'security.resource_not_found';

    public function __construct(
        public readonly ?int $organizationId,
        public readonly ?int $actorUserId,
        public readonly string $resource,
        public readonly ?string $publicId,
        public readonly bool $fromModelLookup = false,
    ) {
        parent::__construct('');
    }

    /**
     * Con lo que se sepa en el manejador: la organización y el actor si hay contexto, el alias del modelo si está en el
     * mapa de morfismo, y nunca un `public_id` (no es fiable: puede ser un identificador interno o ninguno).
     */
    /** @param  ModelNotFoundException<Model>  $e */
    public static function fromModelNotFound(ModelNotFoundException $e): self
    {
        $context = app(OrganizationContext::class);
        $model = $e->getModel();
        $alias = is_subclass_of($model, Model::class) ? array_search($model, Relation::morphMap(), true) : false;

        return new self(
            $context->hasContext() ? $context->organizationId() : null,
            app(AuditExecution::class)->actorUserId(),
            is_string($alias) ? $alias : 'unknown',
            null,
            true,
        );
    }

    /** Un identificador mal formado no se registra: es texto libre del cliente. */
    public function logSecurityEvent(): void
    {
        Log::warning(self::CATEGORY, [
            'event.category' => self::CATEGORY,
            'organization_id' => $this->organizationId,
            'actor_user_id' => $this->actorUserId,
            'resource' => $this->resource,
        ] + match (true) {
            $this->fromModelLookup => ['via' => 'model_not_found'],
            $this->publicId === null => ['malformed' => true],
            default => ['public_id' => $this->publicId],
        });
    }
}
