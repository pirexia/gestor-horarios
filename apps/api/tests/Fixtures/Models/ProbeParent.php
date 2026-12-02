<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Modelo de la tabla de sonda padre (spec §10). Extiende el modelo base de organización (T-17). */
final class ProbeParent extends OrganizationModel
{
    protected $table = 'probe_parents';

    protected $fillable = ['public_id', 'code', 'secret_note'];

    /** @return HasMany<ProbeChild, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(ProbeChild::class, 'parent_id');
    }
}
