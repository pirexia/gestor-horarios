<?php

declare(strict_types=1);

namespace App\Support\Organization;

/** Enumerador por defecto de la aplicación hasta el 0.8: no enumera nada y lo dice con un error tipado. La suite lo sustituye por la sonda (DEC-34). */
final class DenyingActiveOrganizations implements ActiveOrganizations
{
    public function ids(): array
    {
        throw ActiveOrganizationsUnavailable::notAvailable();
    }
}
