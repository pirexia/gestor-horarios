<?php

declare(strict_types=1);

namespace Tests\Fixtures\Organization;

use App\Support\Organization\PlatformActiveOrganizations;
use Illuminate\Database\ConnectionInterface;

/** Enumerador de sonda (DEC-34): toda fila de `probe_organizations`; el 0.8 lo sustituye por la tabla real. Solo tests. */
final class ProbeActiveOrganizations extends PlatformActiveOrganizations
{
    protected function enumerate(ConnectionInterface $platform): array
    {
        return array_map(static fn (object $row): int => (int) $row->id, $platform->table('probe_organizations')->orderBy('id')->get(['id'])->all());
    }
}
