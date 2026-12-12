<?php

declare(strict_types=1);

namespace Tests\Fixtures\Modules\Zfix\Domain\Models;

use App\Support\Audit\Auditable;
use App\Support\Audit\AuditValue;
use App\Support\Audit\RecordsAudit;
use App\Support\Organization\OrganizationModel;
use Illuminate\Database\Eloquent\Concerns\HasUlids;

/**
 * Entidad `FixtureThing` (tabla `zfix_things`, alias de auditoría `zfix_thing`) del módulo ZFIX. Generada por
 * `make:module` (stubs v1, spec 0.10, DEC-134). La política de valores está vacía porque la tabla generada no
 * tiene columnas sujetas a política: al añadir una columna, REQ-CORE-084 obliga a declarar la suya (`valor` u `oculto`).
 */
final class FixtureThing extends OrganizationModel implements Auditable
{
    use HasUlids;
    use RecordsAudit;

    protected $table = 'zfix_things';

    /**
     * El identificador público es un ULID en minúsculas; la clave interna es el `id` numérico.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /** @return array<string, AuditValue> */
    public function auditValuePolicy(): array
    {
        return [];
    }

    /** @return list<string> */
    public function sensitiveAttributes(): array
    {
        return [];
    }
}
