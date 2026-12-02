<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Comportamiento de un modelo de organización (ADR-002 §5): scope global, `organization_id` rellenado desde el
 * contexto al crear (REQ-CORE-003), nunca asignable ni modificable (REQ-CORE-023) y contexto obligatorio también
 * al actualizar y borrar (REQ-CORE-001).
 *
 * @mixin Model
 */
trait BelongsToOrganization
{
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new OrganizationScope);

        static::creating(static function (Model $model): void {
            $organizationId = app(OrganizationContext::class)->organizationId();
            $given = $model->getAttribute(OrganizationScope::COLUMN);

            if ($given !== null && (int) $given !== $organizationId) {
                throw OrganizationIdImmutable::onCreate();
            }

            $model->setAttribute(OrganizationScope::COLUMN, $organizationId);
        });

        // Las operaciones sobre INSTANCIA (save, update, increment, delete) no pasan por el scope: se comprueba aquí que
        // la fila cargada es de la organización en curso (original, no el atributo, que un test o un bug podría tocar).
        static::updating(static function (Model $model): void {
            $organizationId = app(OrganizationContext::class)->organizationId();

            if ($model->isDirty(OrganizationScope::COLUMN)) {
                throw OrganizationIdImmutable::onUpdate();
            }
            if ((int) $model->getOriginal(OrganizationScope::COLUMN) !== $organizationId) {
                throw ForeignOrganizationRecord::onUpdate();
            }
        });

        static::deleting(static function (Model $model): void {
            $organizationId = app(OrganizationContext::class)->organizationId();

            if ((int) $model->getOriginal(OrganizationScope::COLUMN) !== $organizationId) {
                throw ForeignOrganizationRecord::onDelete();
            }
        });
    }

    /**
     * Punto común de TODAS las consultas del modelo, con o sin scope global: `save`/`update`/`delete` de instancia,
     * `increment`, `fresh`, `refresh`, `newQueryWithoutScopes()` y `newQueryWithoutRelationships()` construyen su
     * consulta desde aquí. Añade el predicado de organización también a las que no aplican el scope (sec#1). Sin contexto
     * lanza {@see OrganizationContextMissing}.
     *
     * @return Builder<static>
     */
    public function newModelQuery()
    {
        return parent::newModelQuery()->where( // @phpstan-ignore return.type (el genérico de Builder<static> no se propaga por parent)
            $this->qualifyColumn(OrganizationScope::COLUMN),
            '=',
            app(OrganizationContext::class)->organizationId(),
        );
    }

    /** `organization_id` nunca es asignable en masa, aunque un modelo lo liste en `$fillable`. */
    public function isFillable($key): bool
    {
        return $key !== OrganizationScope::COLUMN && parent::isFillable($key);
    }
}
