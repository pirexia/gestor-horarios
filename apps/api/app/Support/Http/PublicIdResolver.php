<?php

declare(strict_types=1);

namespace App\Support\Http;

use App\Support\Audit\AuditExecution;
use App\Support\Audit\AuditRegistry;
use App\Support\Audit\InvalidAuditData;
use App\Support\Organization\OrganizationContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Único resolutor de `public_id` de las rutas (spec 0.9 §5.5, DEC-113; ADR-004 §9; REQ-CORE-092): valida la forma, busca
 * bajo el scope de organización (y la RLS) y, si no hay fila, lanza {@see ResourceNotFound}. Un recurso ajeno, uno
 * inexistente y un identificador mal formado son indistinguibles para el cliente.
 */
final class PublicIdResolver
{
    public function __construct(
        private readonly AuditRegistry $registry,
        private readonly AuditExecution $execution,
        private readonly OrganizationContext $context,
    ) {}

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     *
     * @throws ResourceNotFound
     */
    public function resolve(string $model, string $publicId): Model
    {
        $instance = new $model;
        $resource = $this->registry->aliasForTable($instance->getTable())
            ?? throw new InvalidAuditData("La tabla «{$instance->getTable()}» no tiene alias en el registro de auditoría.");

        $wellFormed = Str::isUlid($publicId);
        $found = $wellFormed ? $model::query()->where($instance->qualifyColumn('public_id'), $publicId)->first() : null;

        // Un único `throw`: con `APP_DEBUG` la traza tampoco distingue los tres casos.
        return $found ?? throw new ResourceNotFound(
            $this->context->organizationId(),
            $this->execution->actorUserId(),
            $resource,
            $wellFormed ? $publicId : null,
        );
    }
}
