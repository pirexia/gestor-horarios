<?php

declare(strict_types=1);

namespace App\Support\Organization;

use Illuminate\Http\Request;

/** Resolutor por defecto hasta el 1.2: no identifica a nadie (falla en cerrado, REQ-CORE-052). */
final class DenyingRequestOrganizationResolver implements RequestOrganizationResolver
{
    public function resolve(Request $request): ?int
    {
        return null;
    }
}
