<?php

declare(strict_types=1);

namespace Tests\Fixtures\Organization;

use App\Support\Organization\OrganizationResolver;
use Illuminate\Support\Facades\DB;

/**
 * Implementación de sonda de {@see OrganizationResolver} (DEC-23): lee `probe_organizations`; la sonda se conserva
 * (DEC-74) junto al resolutor real sobre `organizations`. La raíz tiene RLS (`id = contexto`), así que antes de haber contexto solo se puede consultar con
 * `horarios_platform` (BYPASSRLS), y solo para convertir un `public_id` en ID: ningún dato de negocio.
 */
final class ProbeOrganizationResolver implements OrganizationResolver
{
    public function resolve(string $publicId): ?int
    {
        $row = DB::connection('pgsql_platform')->table('probe_organizations')->where('public_id', $publicId)->first();

        return $row === null ? null : (int) $row->id;
    }
}
