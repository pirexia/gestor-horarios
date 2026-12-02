<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Illuminate\Database\Eloquent\Model;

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
}
