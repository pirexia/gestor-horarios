<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Constructor Eloquent de todo modelo de organización (ADR-002 §5, sec#1): garantiza el predicado de organización en
 * TODA consulta, también en la ruta sin scope (`newQueryWithoutScopes()`, `withoutGlobalScopes()`, `newModelQuery()` de
 * las operaciones de instancia, `update`/`delete` masivos), y de forma que un `orWhere()` del llamante no lo escape.
 *
 * Con el scope global registrado, `applyScopes()` de Laravel ya agrupa los wheres del llamante y añade el predicado
 * fuera del grupo (`(… or …) and organization_id = ?`): no se duplica. Sin él, aquí se agrupan los wheres del llamante
 * en un cierre y se añade `and organization_id = ?` por fuera. Sin contexto lanza {@see OrganizationContextMissing}.
 *
 * Todos los caminos de ejecución del Builder (get, first, update, delete, increment, exists, aggregates, cursor…)
 * pasan por `applyScopes()` o `toBase()`, que lo llama.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
final class OrganizationBuilder extends Builder
{
    public function applyScopes()
    {
        $builder = parent::applyScopes();

        if (isset($this->scopes[OrganizationScope::class])) {
            return $builder;   // el scope global agrupa y añade el predicado
        }

        // Sin scope: copia (applyScopes puede devolver $this) con los wheres del llamante agrupados.
        $builder = clone $builder;
        $query = $builder->getQuery();
        $organizationId = app(OrganizationContext::class)->organizationId();

        if ($query->wheres !== []) {
            $nested = $query->forNestedWhere();
            $nested->wheres = $query->wheres;
            $nested->setBindings($query->getRawBindings()['where'], 'where');

            $query->wheres = [];
            $query->setBindings([], 'where');
            $query->addNestedWhereQuery($nested);
        }

        $query->where($builder->getModel()->qualifyColumn(OrganizationScope::COLUMN), '=', $organizationId);

        return $builder;
    }
}
