<?php

declare(strict_types=1);

namespace App\Support\Organization;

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

        static::updating(static function (Model $model): void {
            app(OrganizationContext::class)->organizationId();

            if ($model->isDirty(OrganizationScope::COLUMN)) {
                throw OrganizationIdImmutable::onUpdate();
            }
        });

        static::deleting(static function (): void {
            app(OrganizationContext::class)->organizationId();
        });
    }

    /** `organization_id` nunca es asignable en masa, aunque un modelo lo liste en `$fillable`. */
    public function isFillable($key): bool
    {
        return $key !== OrganizationScope::COLUMN && parent::isFillable($key);
    }
}
