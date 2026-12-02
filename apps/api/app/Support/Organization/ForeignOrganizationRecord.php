<?php

declare(strict_types=1);

namespace App\Support\Organization;

use LogicException;

/**
 * Una instancia de modelo cargada en OTRA organización se intentó actualizar o borrar en la organización en curso
 * (operación sobre instancia que no pasa por el scope global, ADR-002 §5). Falla en cerrado y sin datos del registro.
 */
final class ForeignOrganizationRecord extends LogicException
{
    public static function onUpdate(): self
    {
        return new self('El registro pertenece a otra organización: no puede actualizarse en la organización en curso.');
    }

    public static function onDelete(): self
    {
        return new self('El registro pertenece a otra organización: no puede borrarse en la organización en curso.');
    }
}
