<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Modelo de la tabla de sonda hija (spec §10). */
final class ProbeChild extends OrganizationModel
{
    protected $table = 'probe_children';

    protected $fillable = ['parent_id', 'label'];

    /** @return BelongsTo<ProbeParent, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(ProbeParent::class, 'parent_id');
    }
}
