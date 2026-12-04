<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Modelo de sonda CON SoftDeletes sobre la tabla padre (columna `deleted_at`): ejercita la papelera y `forceDelete()`. Spec §10. */
final class ProbeSoftParent extends OrganizationModel
{
    use SoftDeletes;

    protected $table = 'probe_parents';
}
