<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Modelo base de toda tabla de organización (ADR-002 §5). Todo modelo de negocio lo extiende (T-17).
 */
abstract class OrganizationModel extends Model
{
    use BelongsToOrganization;

    /**
     * El identificador interno y la organización no se serializan nunca (la API usa `public_id`). Un modelo que
     * declare su propio `$hidden` debe conservar estos dos (lo comprueba el test de arquitectura).
     *
     * @var list<string>
     */
    protected $hidden = ['id', 'organization_id'];

    /** La API identifica por `public_id` (REQ-CORE-092). */
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * La vinculación implícita de ruta está PROHIBIDA para los modelos de organización (REQ-CORE-092, issue #99):
     * `SubstituteBindings` corre antes que `ResolveOrganization`, así que no hay contexto de organización ni se puede
     * resolver por `PublicIdResolver`. Un controlador recibe el `public_id` como texto y lo resuelve con él (T-17 prohíbe
     * además tipar el parámetro con un modelo).
     *
     * @param  mixed  $value
     * @param  string|null  $field
     * @return never
     */
    public function resolveRouteBinding($value, $field = null)
    {
        throw new LogicException('Un modelo de organización no se vincula de forma implícita: recibe el public_id como texto y lo resuelve PublicIdResolver.');
    }

    /**
     * @param  string  $childType
     * @param  mixed  $value
     * @param  string|null  $field
     * @return never
     */
    public function resolveChildRouteBinding($childType, $value, $field)
    {
        throw new LogicException('La vinculación implícita de hijos no está admitida: se resuelve cada identificador con PublicIdResolver.');
    }
}
