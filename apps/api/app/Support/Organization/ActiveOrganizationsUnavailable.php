<?php

declare(strict_types=1);

namespace App\Support\Organization;

use RuntimeException;

/** No se pueden enumerar las organizaciones (sin enumerador real o credencial sin BYPASSRLS): falla en cerrado, nunca devuelve «ninguna». */
final class ActiveOrganizationsUnavailable extends RuntimeException
{
    public static function notAvailable(): self
    {
        return new self(__('organizations.scheduler.enumerator_unavailable'));
    }

    public static function withoutBypassRls(): self
    {
        return new self(__('organizations.scheduler.platform_without_bypassrls'));
    }
}
