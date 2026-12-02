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
}
