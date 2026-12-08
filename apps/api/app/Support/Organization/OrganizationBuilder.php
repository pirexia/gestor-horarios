<?php

declare(strict_types=1);

namespace App\Support\Organization;

use App\Support\Audit\GuardsAuditedWrites;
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
 * QUÉ CUBRE (pasan por `applyScopes()`, directamente o por `toBase()`): get, first, find, count, exists, agregados, pluck,
 * value, cursor, lazy, chunk, paginate, update, delete e increment/decrement del Builder, `forceDelete()` (sobrescrito
 * aquí: el de Laravel llama a `$this->query->delete()` sin pasar por `applyScopes()`, y es también lo que usa
 * `SoftDeletes::forceDelete()` de instancia), las operaciones de instancia (save, delete, fresh, refresh), eager
 * loading y relaciones. Las subconsultas de `whereHas`/`withCount` fijan la organización al construirse (el modelo
 * relacionado también es de organización).
 *
 * QUÉ NO CUBRE, y lo frena solo la RLS (ADR-002): `DB::table()` y el query builder base (`getQuery()`), `insert`,
 * `upsert`, `updateOrInsert` e `insertOrIgnore` masivos, `update(['organization_id' => …])` masivo (el predicado fija la
 * fila de origen, no el valor nuevo), pivotes de `belongsToMany` sin modelo, `truncate`, `fromQuery()` y SQL crudo. Por
 * eso `app/` fuera de `app/Support` no puede usarlos (test de arquitectura T-17) y hay tests con la RLS activa.
 *
 * Sobre un modelo auditable, además, toda escritura exige una operación de instancia auditada ({@see GuardsAuditedWrites},
 * ADR-004 §3 y §5).
 *
 * LATENTE: `unions`, `havings` y `fromSub` no se agrupan; con ellos el predicado externo no alcanza a las ramas de la
 * unión o de la subconsulta (la RLS sí). Hoy ningún código los usa.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
final class OrganizationBuilder extends Builder
{
    use GuardsAuditedWrites;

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

    /**
     * El `forceDelete()` de Laravel llama a `$this->query->delete()` y se salta `applyScopes()`: sin esto, un
     * `forceDelete()` masivo (o el de instancia con SoftDeletes) perdería el predicado de organización. Se conserva
     * la semántica de Laravel (ningún otro scope global, tampoco el de SoftDeletes: borra también lo ya en la papelera)
     * y se añade solo el predicado de organización.
     */
    protected function performForceDelete(): mixed
    {
        return (clone $this)->withoutGlobalScopes()->toBase()->delete();
    }
}
