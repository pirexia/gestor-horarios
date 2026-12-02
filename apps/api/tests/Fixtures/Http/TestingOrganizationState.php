<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

/**
 * Estado del SERVIDOR que dice qué organización es la «autenticada» en las rutas de prueba (DEC-24, D-36): en Pest lo
 * fija el test; en el E2E real lo fijará una variable de entorno del proceso de la API. Nunca la petición.
 */
final class TestingOrganizationState
{
    private ?int $organizationId = null;

    public function set(?int $organizationId): void
    {
        $this->organizationId = $organizationId;
    }

    public function get(): ?int
    {
        return $this->organizationId;
    }
}
