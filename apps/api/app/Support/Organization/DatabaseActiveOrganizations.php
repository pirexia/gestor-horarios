<?php

declare(strict_types=1);

namespace App\Support\Organization;

use App\Support\Database\OrganizationSchema;
use Illuminate\Database\ConnectionInterface;

/**
 * Enumerador real (DEC-76, DEC-77; REQ-CORE-074): solo las organizaciones en estado `activa`. Lee con
 * `horarios_platform` y únicamente las columnas que tiene concedidas, `id` y `status`.
 */
final class DatabaseActiveOrganizations extends PlatformActiveOrganizations
{
    protected function enumerate(ConnectionInterface $platform): array
    {
        return array_map(
            static fn (object $row): int => (int) $row->id,
            $platform->table(OrganizationSchema::ROOT_TABLE)->where('status', 'activa')->orderBy('id')->get(['id'])->all(),
        );
    }
}
