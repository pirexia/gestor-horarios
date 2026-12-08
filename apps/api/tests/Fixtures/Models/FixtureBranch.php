<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Modelo de *fixture* sobre la tabla REAL `branches` (REQ-CORE-081): el 0.8 no tiene modelos en la aplicación (DEC-65).
 * El 1.1 trae el modelo del módulo CORE.
 */
final class FixtureBranch extends OrganizationModel
{
    use HasUlids;
    use SoftDeletes;

    protected $table = 'branches';

    protected $fillable = ['code', 'name', 'country_code', 'region_code', 'municipality_code', 'timezone'];

    /** @return list<string> */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }
}
