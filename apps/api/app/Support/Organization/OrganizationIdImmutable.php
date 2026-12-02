<?php

declare(strict_types=1);

namespace App\Support\Organization;

use LogicException;

/** Intento de crear un registro con la organización de otra, o de cambiar el `organization_id` de uno existente (REQ-CORE-023). */
final class OrganizationIdImmutable extends LogicException
{
    public static function onCreate(): self
    {
        return new self('organization_id no puede ser distinto del contexto de organización al crear un registro.');
    }

    public static function onUpdate(): self
    {
        return new self('organization_id no puede modificarse una vez creado el registro.');
    }
}
