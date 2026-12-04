<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Modelo de sonda CON SoftDeletes sobre la tabla padre (sin columna `deleted_at`: solo sirve para ejercitar
 * `forceDelete()` de instancia, que no consulta esa columna). Spec §10, REQ-CORE-002.
 */
final class ProbeSoftParent extends OrganizationModel
{
    use SoftDeletes;

    protected $table = 'probe_parents';
}
