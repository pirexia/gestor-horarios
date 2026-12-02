<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Scope global de organización (ADR-002 §1, §5): segunda barrera tras RLS. Añade el predicado indexado y da la
 * semántica de «no encontrado» a una fila ajena. Sin contexto lanza {@see OrganizationContextMissing}.
 *
 * `withoutGlobalScope(OrganizationScope::class)` está prohibido en `app/Modules/**` (T-17).
 *
 * @implements Scope<Model>
 */
final class OrganizationScope implements Scope
{
    public const COLUMN = 'organization_id';

    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn(self::COLUMN), '=', app(OrganizationContext::class)->organizationId());
    }
}
